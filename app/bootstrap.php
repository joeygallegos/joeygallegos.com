<?php
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidPathException;
use Illuminate\Database\Capsule\Manager as Capsule;

require_once dirname(dirname(__FILE__)) . '/vendor/autoload.php';
date_default_timezone_set('America/Chicago');
if (session_status() !== PHP_SESSION_ACTIVE) {
	// Select the console cookie before starting PHP or binding Slim's CSRF storage.
	$sessionPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
	if (\App\Middleware\CommanderCodyProtection::usesConsoleSession(is_string($sessionPath) ? $sessionPath : '/')) {
		\App\Middleware\CommanderCodyProtection::configureSession();
	}
	session_start();
}

$config = dirname(__FILE__) . '/env/config.env';
if (!file_exists($config)) {
	throw new \RuntimeException(sprintf('Missing required environment file: %s', $config));
}

try {
	$config = Dotenv::createUnsafeImmutable(__DIR__ . '/env/', 'config.env');
	$config->load();
	$config->required(['DB_NAME', 'DB_USERNAME', 'DB_PASSWORD', 'HOST', 'PORT', 'DRIVER']);
}
catch (InvalidPathException $e) {
	throw new \RuntimeException('Unable to load application environment configuration', 0, $e);
}

/**
 * Create the database capsule
 * @var Capsule
 */
$capsule = new Capsule();
$capsule->addConnection([
	'driver' => getenv('DRIVER'),
	'host' => getenv('HOST'),
	'port' => getenv('PORT'),
	'database' => getenv('DB_NAME'),
	'username' => getenv('DB_USERNAME'),
	'password' => getenv('DB_PASSWORD'),
	'charset' => 'utf8',
	'collation' => 'utf8_unicode_ci',
	'prefix' => ''
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();
