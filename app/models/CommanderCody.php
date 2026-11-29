<?php

namespace App\Models;

use PDO;
use RuntimeException;
use Throwable;

class CommanderCody
{
	// These identifiers are the executor protocol, not executable command text.
	public const COMMANDS = [
		'019b6dee-33e3-7670-9f93-3f76a33b3d02' => ['Play / Pause', 'Toggle playback', 'playback', '▶'],
		'019b6dee-88c3-73dc-9cf9-eb125543e596' => ['Fullscreen', 'Expand video', 'playback', '⛶'],
		'019b6def-ddd5-7871-a65d-fe195ac39b5e' => ['Volume -10%', 'Lower volume', 'playback', '−'],
		'019b6def-593f-70da-a120-cbbbcff7e18f' => ['Volume +10%', 'Raise volume', 'playback', '+'],
		'6e495198-17f1-455c-b44e-eb620c19fab1' => ['Reboot', 'Restart in 60 seconds', 'system', '↻'],
		'25c173df-952f-40e7-94a6-7f6ba77ea01e' => ['Shutdown', 'Power off in 60 seconds', 'system', '⏻'],
	];

	public function __construct(private PDO $pdo) {}

	public static function fromEnvironment(): self
	{
		// Dedicated names prevent the console from accidentally writing to the site's database.
		$settings = [];
		foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $key) {
			$value = getenv('CODY_DB_' . $key);
			if ($value === false || $value === '' || ($key !== 'PASS' && str_contains($value, ';'))) {
				throw new RuntimeException('Console configuration incomplete');
			}
			$settings[$key] = $value;
		}
		return new self(new PDO(
			'mysql:host=' . $settings['HOST'] . ';port=' . $settings['PORT'] . ';dbname=' . $settings['NAME'] . ';charset=utf8mb4',
			$settings['USER'], $settings['PASS'],
			[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
		));
	}

	public static function chainCodes(): ?array
	{
		$write = getenv('CODY_WRITE_NONCE');
		$read = getenv('CODY_READ_NONCE');
		return !$write || !$read || hash_equals($write, $read) ? null : ['write' => $write, 'read' => $read];
	}

	public static function sessionRole(array $state, array $codes): ?string
	{
		$role = $state['role'] ?? '';
		$code = $codes[$role] ?? null;
		// Recheck the binding so rotating a chain code revokes existing sessions.
		return $code !== null && hash_equals(hash('sha256', $code), $state['credential'] ?? '') ? $role : null;
	}

	public static function sessionMfaVerified(array $state, string|false $secret): bool
	{
		return is_string($secret) && $secret !== '' && ($state['until'] ?? 0) > time()
			&& hash_equals(hash('sha256', $secret), $state['mfa_binding'] ?? '');
	}

	public function secret(): string|false
	{
		return $this->pdo->query('SELECT secret_base32 FROM mfa_settings WHERE id=1')->fetchColumn();
	}

	public function enqueue(string $id): void
	{
		if (!isset(self::COMMANDS[$id])) {
			throw new RuntimeException('Unknown command');
		}
		$stmt = $this->pdo->prepare('INSERT INTO orders (source, command_uuid) VALUES (?, ?)');
		$stmt->execute(['66', $id]);
	}

	/**
	 * A non-null pending secret requests first enrollment; it cannot replace an existing row.
	 * The verified secret is returned only to the controller for session binding, never to JSON.
	 * @return array{status: string, secret?: string}
	 */
	public function verifyOtp(string $otp, ?string $pending, bool $operator, int $now): array
	{
		$this->pdo->beginTransaction();
		try {
			// All sessions serialize on this persistent row, including first enrollment.
			// InnoDB is required for throttle/replay checks and enrollment to be atomic.
			$state = $this->pdo->query('SELECT failures, blocked_until, last_step FROM cody_mfa_guard WHERE id=1 FOR UPDATE')->fetch();
			if (!$state) {
				throw new RuntimeException('Missing MFA guard row');
			}
			if ((int)$state['blocked_until'] > $now) {
				$this->pdo->rollBack();
				return ['status' => 'blocked'];
			}
			$current = $this->pdo->query('SELECT secret_base32 FROM mfa_settings WHERE id=1 FOR UPDATE')->fetchColumn();
			if ($pending !== null && (!$operator || $current !== false)) {
				$this->pdo->rollBack();
				return ['status' => 'unavailable'];
			}
			$candidate = $pending ?? ($current ?: '');
			$step = self::matchStep($candidate, $otp, $now);
			if ($step === null || ($pending === null && $step <= (int)$state['last_step'])) {
				$failures = (int)$state['failures'] + 1;
				$blocked = $failures >= 5 ? $now + 300 : 0;
				$stmt = $this->pdo->prepare('UPDATE cody_mfa_guard SET failures=?, blocked_until=? WHERE id=1');
				$stmt->execute([$blocked ? 0 : $failures, $blocked]);
				$this->pdo->commit();
				return ['status' => 'invalid'];
			}
			if ($pending !== null) {
				$stmt = $this->pdo->prepare('INSERT INTO mfa_settings (id,secret_base32) VALUES (1,?)');
				$stmt->execute([$candidate]);
			}
			$stmt = $this->pdo->prepare('UPDATE cody_mfa_guard SET failures=0,blocked_until=0,last_step=? WHERE id=1');
			$stmt->execute([$step]);
			$this->pdo->commit();
			// Bind the session to exactly the secret verified under the lock. An
			// administrative reset after commit must not authorize its replacement.
			return ['status' => 'verified', 'secret' => $candidate];
		} catch (Throwable $e) {
			if ($this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}
			throw $e;
		}
	}

	public static function newSecret(): string
	{
		$bits = '';
		$out = '';
		foreach (str_split(random_bytes(20)) as $byte) {
			$bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
		}
		foreach (str_split($bits, 5) as $chunk) {
			$out .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec($chunk)];
		}
		return $out;
	}

	public static function matchStep(string $secret, string $otp, int $now): ?int
	{
		if (!preg_match('/^[0-9]{6}$/D', $otp)) {
			return null;
		}
		$bits = '';
		$key = '';
		foreach (str_split($secret) as $char) {
			$value = strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char);
			if ($value === false) {
				return null;
			}
			$bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
		}
		foreach (str_split($bits, 8) as $byte) {
			if (strlen($byte) === 8) {
				$key .= chr(bindec($byte));
			}
		}
		if (strlen($key) < 16) {
			return null;
		}
		$step = intdiv($now, 30);
		// Preserve the existing SHA-1, six-digit, ±one-step authenticator contract.
		foreach ([$step, $step - 1, $step + 1] as $candidate) {
			$hash = hash_hmac('sha1', pack('N2', 0, $candidate), $key, true);
			$offset = ord($hash[19]) & 15;
			$number = (unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff) % 1000000;
			if (hash_equals(sprintf('%06d', $number), $otp)) {
				return $candidate;
			}
		}
		return null;
	}
}
