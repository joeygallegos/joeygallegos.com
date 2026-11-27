<?php

namespace App\Controllers;

use App\Models\CommanderCody;
use DI\Container;
use Ramsey\Uuid\Uuid;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

class CommanderCodyController extends BaseController
{
	private const HOME = '/commandercody/';

	public function __construct(Container $container)
	{
		$this->container = $container;
	}

	public function console(Request $request, Response $response): Response
	{
		$write = getenv('CODY_WRITE_NONCE');
		$read = getenv('CODY_READ_NONCE');
		if (!$write || !$read || hash_equals($write, $read)) {
			return $this->failure($request, $response, 'Console configuration incomplete.', 503);
		}
		$state = &$_SESSION['cody'];
		$state ??= [];
		$query = $request->getQueryParams();
		if ($request->getMethod() === 'GET' && isset($query['nonce'])) {
			$nonce = is_string($query['nonce']) ? $query['nonce'] : '';
			$role = hash_equals($write, $nonce) ? 'write' : (hash_equals($read, $nonce) ? 'read' : '');
			// Never replace $_SESSION: Slim's CSRF storage holds a reference into it.
			$state = [];
			session_regenerate_id(true);
			if ($role !== '') {
				$state = ['role' => $role, 'credential' => hash('sha256', $nonce)];
			} elseif (Uuid::isValid($nonce)) {
				// Carry only a rejected UUID through the clean-URL redirect for one
				// error response. Successful credentials remain stored only as hashes.
				$state['rejected_chain_code'] = $nonce;
			}
			return $this->home($response);
		}
		$operator = ($state['role'] ?? '') === 'write';
		// Recheck the credential binding on every request so rotation revokes old sessions.
		$expected = $operator ? $write : (($state['role'] ?? '') === 'read' ? $read : '');
		if ($expected === '' || !hash_equals(hash('sha256', $expected), $state['credential'] ?? '')) {
			$rejectedCode = $state['rejected_chain_code'] ?? 'not provided';
			$state = [];
			return $this->failure($request, $response, "Invalid access with that chain code\nUUID: " . $rejectedCode, 403);
		}
		$state['post_token'] ??= bin2hex(random_bytes(32));
		try {
			$model = $this->container->get(CommanderCody::class);
			$secret = $model->secret();
		} catch (Throwable $e) {
			// Driver exceptions may contain database names, addresses or credentials.
			error_log('Commander Cody database unavailable');
			return $this->failure($request, $response, 'Console database unavailable.', 503);
		}
		if (!$this->verified($secret)) {
			unset($state['until'], $state['mfa_binding']);
		}
		if ($request->getMethod() === 'POST') {
			$body = $request->getParsedBody();
			$body = is_array($body) ? $body : [];
			$field = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
			if (!hash_equals($state['post_token'], $field('post_token'))) {
				return $this->finish($request, $response, false, 'Stale or duplicate request blocked.', 409);
			}
			// PHP's locking session handler serializes consumption across concurrent requests.
			$state['post_token'] = bin2hex(random_bytes(32));
			try {
				switch ($field('op')) {
					case 'logout':
						unset($state['until'], $state['mfa_binding'], $state['pending']);
						session_regenerate_id(true);
						return $this->finish($request, $response, true, 'Console locked.');
					case 'run_command':
						if (!$operator) {
							return $this->finish($request, $response, false, 'Read-only Chain Code.', 403);
						}
						if (!$this->verified($secret)) {
							return $this->finish($request, $response, false, 'Session expired. Verify MFA again.', 401);
						}
						$id = $field('command');
						if (!isset(CommanderCody::COMMANDS[$id])) {
							return $this->finish($request, $response, false, 'Unknown command.', 400);
						}
						$model->enqueue($id);
						return $this->finish($request, $response, true, 'Order queued: ' . CommanderCody::COMMANDS[$id][0]);
					case 'login_mfa':
					case 'enroll_confirm':
						$enroll = $field('op') === 'enroll_confirm';
						$result = $model->verifyOtp($field('otp'), $enroll ? ($state['pending'] ?? '') : null, $operator, time());
						if ($result['status'] !== 'verified') {
							[$message, $status] = match ($result['status']) {
								'blocked' => ['Too many attempts. Try again in a few minutes.', 429],
								'unavailable' => ['Enrollment unavailable.', 403],
								default => ['Invalid or already used code.', 401],
							};
							return $this->finish($request, $response, false, $message, $status);
						}
						unset($state['pending']);
						session_regenerate_id(true);
						// Commands never refresh this deadline: re-verification is required after ten minutes.
						$state['until'] = time() + 600;
						$state['mfa_binding'] = hash('sha256', $result['secret']);
						return $this->finish($request, $response, true, 'MFA verified. Console unlocked.');
				}
				return $this->finish($request, $response, false, 'Unknown operation.', 400);
			} catch (Throwable $e) {
				error_log('Commander Cody operation failed');
				return $this->finish($request, $response, false, 'Server error. Order status is unknown; do not automatically retry.', 500);
			}
		}
		$active = $this->verified($secret);
		if ($secret === false && $operator) {
			$state['pending'] ??= CommanderCody::newSecret();
		}
		$flash = $state['flash'] ?? null;
		unset($state['flash']);
		return $this->container->get('view')->render($response, 'commandercody.twig', [
			'operator' => $operator, 'active' => $active, 'enrolled' => $secret !== false,
			'pending' => $secret === false && $operator ? $state['pending'] : '',
			'remaining' => max(0, ($state['until'] ?? 0) - time()), 'flash' => $flash,
			'commands' => CommanderCody::COMMANDS, 'post_token' => $state['post_token'],
			'csrf' => $this->csrf($request),
		]);
	}

	private function verified(string|false $secret): bool
	{
		$state = $_SESSION['cody'] ?? [];
		return is_string($secret) && $secret !== '' && ($state['until'] ?? 0) > time()
			&& hash_equals(hash('sha256', $secret), $state['mfa_binding'] ?? '');
	}

	private function csrf(Request $request): array
	{
		return ['csrf_name' => $request->getAttribute('csrf_name'), 'csrf_value' => $request->getAttribute('csrf_value')];
	}

	private function home(Response $response): Response
	{
		return $response->withHeader('Location', self::HOME)->withStatus(303);
	}

	private function failure(Request $request, Response $response, string $message, int $status): Response
	{
		if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
			return $this->responseWithJson($request, $response, ['ok' => false, 'message' => $message, 'reload_required' => true], $status);
		}
		$response->getBody()->write($message);
		return $response->withHeader('Content-Type', 'text/plain; charset=UTF-8')->withStatus($status);
	}

	private function finish(Request $request, Response $response, bool $ok, string $message, int $status = 200): Response
	{
		if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
			return $this->responseWithJson($request, $response, [
				'ok' => $ok, 'message' => $message, 'csrf' => $this->csrf($request),
				'post_token' => $_SESSION['cody']['post_token'],
				'session_remaining' => max(0, ($_SESSION['cody']['until'] ?? 0) - time()),
			], $status);
		}
		$_SESSION['cody']['flash'] = [$ok, $message];
		return $this->home($response);
	}
}
