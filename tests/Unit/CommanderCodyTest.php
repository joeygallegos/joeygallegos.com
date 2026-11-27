<?php

declare(strict_types=1);

use App\Middleware\CommanderCodyProtection;
use App\Middleware\CsrfFailureHandler;
use App\Middleware\FormValidation\PreserveInputMiddleware;
use App\Middleware\FormValidation\ValidationErrorsMiddleware;
use App\Models\CommanderCody;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

final class CommanderCodyTest extends TestCase
{
	private \Slim\App $app;
	private CodyMemoryPdo $database;
	private array $environment = [];
	private array $session;
	private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
	private const PLAY = '019b6dee-33e3-7670-9f93-3f76a33b3d02';

	protected function setUp(): void
	{
		$this->session = $_SESSION;
		$_SESSION = [];
		foreach (['CODY_ENABLED' => 'true', 'CODY_WRITE_NONCE' => 'test-operator', 'CODY_READ_NONCE' => 'test-observer', 'ENVIRONMENT' => 'production'] as $key => $value) {
			$this->environment[$key] = getenv($key);
			putenv($key . '=' . $value);
		}
		$this->database = new CodyMemoryPdo();
		$container = new Container();
		$container->set('contactFormLogger', new \Psr\Log\NullLogger());
		$container->set('randomGenerator', new class {
			public function generateString(int $length, string $alphabet): string
			{
				return str_repeat($alphabet[0], $length);
			}
		});
		$container->set(CommanderCody::class, new CommanderCody($this->database));
		$view = Twig::create(dirname(__DIR__, 2) . '/app/views', ['cache' => false]);
		$view->getEnvironment()->addGlobal('old_form_data', []);
		$view->getEnvironment()->addGlobal('form_errors', []);
		$container->set('view', $view);
		AppFactory::setContainer($container);
		$app = AppFactory::create();
		$storage = null;
		$guard = new Guard($app->getResponseFactory(), 'csrf', $storage, new CsrfFailureHandler($app->getResponseFactory()));
		$app->add(new ValidationErrorsMiddleware($container));
		$app->add(new PreserveInputMiddleware($container));
		$app->add(TwigMiddleware::createFromContainer($app));
		$app->add($guard);
		$app->addErrorMiddleware(false, false, false);
		$app->add(new CommanderCodyProtection());
		require dirname(__DIR__, 2) . '/app/routes.php';
		$this->app = $app;
	}

	protected function tearDown(): void
	{
		$_SESSION = $this->session;
		foreach ($this->environment as $key => $value) {
			$value === false ? putenv($key) : putenv($key . '=' . $value);
		}
	}

	public function testCompleteLifecycleQueuesSixExactOrdersAndSupportsSequentialTaps(): void
	{
		$tokens = $this->unlock();
		$deadline = $_SESSION['cody']['until'];
		$expected = [
			'019b6dee-33e3-7670-9f93-3f76a33b3d02', '019b6dee-88c3-73dc-9cf9-eb125543e596',
			'019b6def-ddd5-7871-a65d-fe195ac39b5e', '019b6def-593f-70da-a120-cbbbcff7e18f',
			'6e495198-17f1-455c-b44e-eb620c19fab1', '25c173df-952f-40e7-94a6-7f6ba77ea01e',
		];
		foreach ($expected as $id) {
			$response = $this->post($tokens, ['op' => 'run_command', 'command' => $id]);
			self::assertSame(200, $response->getStatusCode());
			$result = json_decode((string)$response->getBody(), true);
			self::assertTrue($result['ok']);
			self::assertStringStartsWith('Order queued:', $result['message']);
			$tokens = $this->responseTokens($response);
			self::assertSame($deadline, $_SESSION['cody']['until'], 'Commands must not extend MFA expiry');
		}
		self::assertSame(array_map(static fn ($id) => ['66', $id], $expected), $this->database->orders);
		self::assertSame(200, $this->request('GET')->getStatusCode());
		self::assertCount(6, $this->database->orders, 'Refreshing must not repeat a command');
	}

	public function testReplayAndStaleTabRecoverWithoutExecutingUntilDeliberatelyResubmitted(): void
	{
		$firstTab = $this->unlock();
		$secondTab = $this->tokens((string)$this->request('GET')->getBody());
		$this->post($firstTab, ['op' => 'run_command', 'command' => self::PLAY]);
		$replay = $this->post($firstTab, ['op' => 'run_command', 'command' => self::PLAY]);
		self::assertSame(409, $replay->getStatusCode());
		self::assertSame('no-store', $replay->getHeaderLine('Cache-Control'));
		$stale = $this->post($secondTab, ['op' => 'run_command', 'command' => self::PLAY]);
		self::assertSame(409, $stale->getStatusCode());
		self::assertCount(1, $this->database->orders);
		$recovered = $this->post($this->responseTokens($stale), ['op' => 'run_command', 'command' => self::PLAY]);
		self::assertSame(200, $recovered->getStatusCode());
		self::assertCount(2, $this->database->orders);
	}

	public function testObserverCannotEnqueueEvenWithForgedValidPost(): void
	{
		$tokens = $this->unlock('test-observer');
		self::assertStringContainsString('Observer mode: controls disabled.', (string)$this->request('GET')->getBody());
		$response = $this->post($tokens, ['op' => 'run_command', 'command' => self::PLAY]);
		self::assertSame(403, $response->getStatusCode());
		self::assertSame([], $this->database->orders);
	}

	public function testExpirySecretResetAndCredentialRotationRevokeAccess(): void
	{
		$tokens = $this->unlock();
		$_SESSION['cody']['until'] = time();
		self::assertSame(401, $this->post($tokens, ['op' => 'run_command', 'command' => self::PLAY])->getStatusCode());
		$_SESSION['cody']['until'] = time() + 600;
		$this->database->secret = CommanderCody::newSecret();
		$tokens = $this->tokens((string)$this->request('GET')->getBody());
		self::assertArrayNotHasKey('until', $_SESSION['cody']);
		self::assertSame(401, $this->post($tokens, ['op' => 'run_command', 'command' => self::PLAY])->getStatusCode());
		putenv('CODY_WRITE_NONCE=rotated-operator');
		self::assertSame(403, $this->request('GET')->getStatusCode());
		self::assertSame([], $this->database->orders);
	}

	public function testInvalidInputLogoutAndDatabaseFailureAreSafe(): void
	{
		$tokens = $this->unlock();
		$bad = $this->post($tokens, ['op' => 'run_command', 'command' => ['bad']]);
		self::assertSame(400, $bad->getStatusCode());
		$this->database->failInsert = true;
		$failed = $this->post($this->responseTokens($bad), ['op' => 'run_command', 'command' => self::PLAY]);
		self::assertSame(500, $failed->getStatusCode());
		self::assertStringNotContainsString('private-database-detail', (string)$failed->getBody());
		self::assertSame('no-store', $failed->getHeaderLine('Cache-Control'));
		$locked = $this->post($this->responseTokens($failed), ['op' => 'logout']);
		self::assertSame(200, $locked->getStatusCode());
		self::assertArrayNotHasKey('until', $_SESSION['cody']);
		self::assertSame([], $this->database->orders);
	}

	public function testHttpAndEncodedRouteAliasesCannotBypassProtection(): void
	{
		foreach (['/commandercody', '/commandercody/', '/%63ommandercody/', '/commandercody%2F'] as $path) {
			self::assertTrue(CommanderCodyProtection::isConsolePath($path));
			$response = $this->request('GET', [], [], 'http://localhost' . $path);
			self::assertSame(403, $response->getStatusCode());
			self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
			self::assertStringContainsString("script-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
		}
		$response = $this->request('GET', [], ['nonce' => 'test-operator'], 'https://localhost/%63ommandercody/');
		self::assertSame(303, $response->getStatusCode());
		self::assertSame('/commandercody/', $response->getHeaderLine('Location'));
		self::assertFalse(CommanderCodyProtection::isConsolePath('/contact/session'));
	}

	public function testMissingConfigurationInvalidCredentialAndUnavailableDatabaseFailClosed(): void
	{
		$denied = $this->request('GET');
		self::assertSame(403, $denied->getStatusCode());
		self::assertSame("Invalid access with that chain code\nUUID: not provided", (string)$denied->getBody());
		$this->request('GET', [], ['nonce' => ['test-operator']]);
		self::assertSame(403, $this->request('GET')->getStatusCode());
		putenv('CODY_WRITE_NONCE=');
		self::assertSame(503, $this->request('GET')->getStatusCode());
		putenv('CODY_WRITE_NONCE=test-observer');
		self::assertSame(503, $this->request('GET')->getStatusCode());
		putenv('CODY_WRITE_NONCE=test-operator');
		$this->request('GET', [], ['nonce' => 'test-operator']);
		$this->database->failRead = true;
		self::assertSame(503, $this->request('GET')->getStatusCode());
	}

	public function testRejectedChainCodeUuidIsDisplayedOnceAfterCleanRedirect(): void
	{
		$uuid = 'c0327baf-b125-41f8-9431-d15a832640ed';
		$redirect = $this->request('GET', [], ['nonce' => $uuid]);
		self::assertSame(303, $redirect->getStatusCode());
		self::assertSame('/commandercody/', $redirect->getHeaderLine('Location'));
		$denied = $this->request('GET');
		self::assertSame(403, $denied->getStatusCode());
		self::assertSame("Invalid access with that chain code\nUUID: " . $uuid, (string)$denied->getBody());
		self::assertSame('text/plain; charset=UTF-8', $denied->getHeaderLine('Content-Type'));
		self::assertSame('no-store', $denied->getHeaderLine('Cache-Control'));
		self::assertSame([], $_SESSION['cody']);
		self::assertStringNotContainsString($uuid, (string)$this->request('GET')->getBody());
		self::assertSame([], $this->database->orders);
	}

	public function testRejectedChainCodeUuidIsIncludedInJsonAndMalformedInputIsNotReflected(): void
	{
		$uuid = 'c0327baf-b125-41f8-9431-d15a832640ed';
		$this->request('GET', [], ['nonce' => $uuid]);
		$denied = $this->request('GET', [], [], 'https://localhost/commandercody/', true);
		self::assertSame(403, $denied->getStatusCode());
		self::assertSame("Invalid access with that chain code\nUUID: " . $uuid, json_decode((string)$denied->getBody(), true)['message']);
		foreach (['<script>alert(1)</script>', ['bad-value']] as $malformed) {
			$this->request('GET', [], ['nonce' => $malformed]);
			self::assertSame("Invalid access with that chain code\nUUID: not provided", (string)$this->request('GET')->getBody());
		}
	}

	public function testSuccessfulChainCodeUuidIsNotRetainedForErrorDisplay(): void
	{
		$uuid = 'c0327baf-b125-41f8-9431-d15a832640ed';
		putenv('CODY_WRITE_NONCE=' . $uuid);
		$this->request('GET', [], ['nonce' => $uuid]);
		self::assertSame('write', $_SESSION['cody']['role']);
		self::assertSame(hash('sha256', $uuid), $_SESSION['cody']['credential']);
		self::assertArrayNotHasKey('rejected_chain_code', $_SESSION['cody']);
		self::assertStringNotContainsString($uuid, (string)$this->request('GET')->getBody());
	}

	public function testNonJavascriptPostsRedirectAndDoNotRepeatOnRefresh(): void
	{
		$tokens = $this->unlock();
		$response = $this->request('POST', $tokens + ['op' => 'run_command', 'command' => self::PLAY]);
		self::assertSame(303, $response->getStatusCode());
		self::assertSame('/commandercody/', $response->getHeaderLine('Location'));
		self::assertStringContainsString('Order queued:', (string)$this->request('GET')->getBody());
		$this->request('GET');
		self::assertCount(1, $this->database->orders);
	}

	public function testTotpMatchesPublishedSha1VectorAndRejectsMalformedCodes(): void
	{
		// RFC 6238 Appendix B uses 8 digits; the existing executor UI uses its last 6.
		self::assertSame(1, CommanderCody::matchStep(self::SECRET, '287082', 59));
		self::assertNull(CommanderCody::matchStep(self::SECRET, '12345x', 59));
		self::assertNull(CommanderCody::matchStep('invalid-secret', '287082', 59));
		self::assertSame(32, strlen(CommanderCody::newSecret()));
	}

	public function testPersistentThrottleReplayAndEnrollmentRules(): void
	{
		$model = new CommanderCody($this->database);
		self::assertSame('verified', $model->verifyOtp('287082', null, true, 59)['status']);
		self::assertSame('invalid', $model->verifyOtp('287082', null, true, 59)['status']);
		for ($i = 0; $i < 4; $i++) {
			self::assertSame('invalid', $model->verifyOtp('bad', null, true, 59)['status']);
		}
		self::assertSame(359, $this->database->guard['blocked_until']);
		self::assertSame('blocked', $model->verifyOtp('287082', null, true, 59)['status']);
		self::assertSame('invalid', $model->verifyOtp('bad', null, true, 360)['status']);
		self::assertSame('unavailable', $model->verifyOtp('287082', self::SECRET, true, 360)['status']);
		$this->database->secret = false;
		self::assertSame('unavailable', $model->verifyOtp('287082', self::SECRET, false, 360)['status']);
		self::assertFalse($this->database->secret);
		self::assertSame('verified', $model->verifyOtp('287082', self::SECRET, true, 59)['status']);
		self::assertSame(self::SECRET, $this->database->secret);
		self::assertFalse($this->database->inTransaction());
	}

	public function testEnrollmentPageDoesNotDiscloseSecretToObservers(): void
	{
		$this->database->secret = false;
		$this->request('GET', [], ['nonce' => 'test-observer']);
		$html = (string)$this->request('GET')->getBody();
		self::assertStringContainsString('Ask an operator', $html);
		self::assertArrayNotHasKey('pending', $_SESSION['cody']);
		$this->request('GET', [], ['nonce' => 'test-operator']);
		$html = (string)$this->request('GET')->getBody();
		self::assertStringContainsString($_SESSION['cody']['pending'], $html);
		self::assertStringNotContainsString('test-operator', $html);
		self::assertStringNotContainsString('cdn.tailwindcss.com', $html);
	}

	public function testFailedEnrollmentRollsBackAndMissingGuardFailsClosed(): void
	{
		$model = new CommanderCody($this->database);
		$this->database->secret = false;
		$this->database->failGuardWrite = true;
		try {
			$model->verifyOtp('287082', self::SECRET, true, 59);
			self::fail('Guard write failure must abort enrollment');
		} catch (RuntimeException $e) {
			self::assertFalse($this->database->secret, 'Partial enrollment must be rolled back');
			self::assertSame(-1, $this->database->guard['last_step']);
			self::assertFalse($this->database->inTransaction());
		}
		$this->database->guard = [];
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Missing MFA guard row');
		$model->verifyOtp('287082', self::SECRET, true, 59);
	}

	public function testFeatureIsNotRegisteredWhenDisabled(): void
	{
		putenv('CODY_ENABLED=false');
		$container = $this->app->getContainer();
		$app = AppFactory::create();
		$app->addErrorMiddleware(false, false, false);
		require dirname(__DIR__, 2) . '/app/routes.php';
		$this->app = $app;
		self::assertSame(404, $this->request('GET')->getStatusCode());
		self::assertSame([], $this->database->orders);
	}

	private function unlock(string $nonce = 'test-operator'): array
	{
		$oldId = session_id();
		$response = $this->request('GET', [], ['nonce' => $nonce]);
		self::assertSame(303, $response->getStatusCode());
		self::assertNotSame($oldId, session_id());
		$html = (string)$this->request('GET')->getBody();
		self::assertStringNotContainsString(self::SECRET, $html);
		$tokens = $this->tokens($html);
		$step = intdiv(time(), 30);
		$hash = hash_hmac('sha1', pack('N2', 0, $step), '12345678901234567890', true);
		$offset = ord($hash[19]) & 15;
		$otp = sprintf('%06d', (unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff) % 1000000);
		$response = $this->post($tokens, ['op' => 'login_mfa', 'otp' => $otp]);
		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		self::assertTrue(json_decode((string)$response->getBody(), true)['ok']);
		return $this->tokens((string)$this->request('GET')->getBody());
	}

	private function tokens(string $html): array
	{
		$result = [];
		preg_match_all('/name="(csrf_name|csrf_value|post_token)" value="([^"]*)"/', $html, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			$result[$match[1]] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
		}
		self::assertCount(3, $result);
		return $result;
	}

	private function responseTokens(\Psr\Http\Message\ResponseInterface $response): array
	{
		$data = json_decode((string)$response->getBody(), true);
		return $data['csrf'] + ['post_token' => $data['post_token']];
	}

	private function post(array $tokens, array $body): \Psr\Http\Message\ResponseInterface
	{
		return $this->request('POST', $tokens + $body, [], 'https://localhost/commandercody/', true);
	}

	private function request(string $method, array $body = [], array $query = [], string $uri = 'https://localhost/commandercody/', bool $json = false): \Psr\Http\Message\ResponseInterface
	{
		$request = (new ServerRequestFactory())->createServerRequest($method, $uri)->withQueryParams($query);
		if ($method === 'POST') {
			$request = $request->withParsedBody($body);
		}
		if ($json) {
			$request = $request->withHeader('Accept', 'application/json');
		}
		return $this->app->handle($request);
	}
}

// In-memory protocol double: exercises production SQL and transaction branches
// without a real consumer, database connection, or possibility of powering off a PC.
final class CodyMemoryPdo extends PDO
{
	public string|false $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
	public array $guard = ['failures' => 0, 'blocked_until' => 0, 'last_step' => -1];
	public array $orders = [];
	public bool $failInsert = false;
	public bool $failRead = false;
	public bool $failGuardWrite = false;
	private bool $transaction = false;
	private array $snapshot = [];

	public function __construct() {}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
	{
		if ($this->failRead) {
			throw new RuntimeException('private-database-detail');
		}
		return new CodyMemoryStatement(str_contains($query, 'cody_mfa_guard') ? $this->guard : $this->secret);
	}

	public function prepare(string $query, array $options = []): PDOStatement|false
	{
		return new CodyMemoryStatement(false, function (array $params) use ($query): void {
			if (str_starts_with($query, 'INSERT INTO orders')) {
				if ($this->failInsert) {
					throw new RuntimeException('private-database-detail');
				}
				$this->orders[] = $params;
			} elseif (str_starts_with($query, 'INSERT INTO mfa_settings')) {
				$this->secret = $params[0];
			} elseif (str_contains($query, 'last_step=?')) {
				if ($this->failGuardWrite) {
					throw new RuntimeException('private-database-detail');
				}
				$this->guard = ['failures' => 0, 'blocked_until' => 0, 'last_step' => $params[0]];
			} else {
				$this->guard['failures'] = $params[0];
				$this->guard['blocked_until'] = $params[1];
			}
		});
	}

	public function beginTransaction(): bool
	{
		$this->snapshot = [$this->secret, $this->guard];
		return $this->transaction = true;
	}

	public function commit(): bool
	{
		$this->transaction = false;
		return true;
	}

	public function rollBack(): bool
	{
		[$this->secret, $this->guard] = $this->snapshot;
		$this->transaction = false;
		return true;
	}

	public function inTransaction(): bool
	{
		return $this->transaction;
	}
}

final class CodyMemoryStatement extends PDOStatement
{
	public function __construct(private mixed $value, private ?Closure $onExecute = null) {}

	public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
	{
		return $this->value;
	}

	public function fetchColumn(int $column = 0): mixed
	{
		return $this->value;
	}

	public function execute(?array $params = null): bool
	{
		($this->onExecute)($params ?? []);
		return true;
	}
}
