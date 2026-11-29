<?php

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

final class CommanderCodyProtection
{
	public static function isConsolePath(string $path): bool
	{
		// Slim decodes once before dispatch; security scoping must use the same path.
		return in_array(rawurldecode($path), ['/commandercody', '/commandercody/'], true);
	}

	public static function isWishlistPath(string $path): bool
	{
		return preg_match('~^/commandercody/wishlist(?:/[0-9]+|/sections|/items(?:/[0-9]+)?)?$~D', rawurldecode($path)) === 1;
	}

	public static function usesConsoleSession(string $path): bool
	{
		return self::isConsolePath($path) || self::isWishlistPath($path);
	}

	public static function configureSession(): void
	{
		// Run before bootstrap starts the session: console credentials must never use
		// the public site's cookie or change its session settings.
		ini_set('session.use_strict_mode', '1');
		ini_set('session.use_only_cookies', '1');
		session_name('CODYSESSID');
		session_set_cookie_params([
			'lifetime' => 0, 'path' => '/commandercody', 'secure' => true,
			'httponly' => true, 'samesite' => 'Strict',
		]);
	}

	public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		if (!self::usesConsoleSession($request->getUri()->getPath())) {
			return $handler->handle($request);
		}

		// Do not trust caller-supplied forwarding headers. TLS termination must
		// configure PHP's scheme at the trusted web-server boundary.
		if ($request->getUri()->getScheme() !== 'https') {
			$response = new Response(403);
			$response->getBody()->write('HTTPS is required for this console.');
		} else {
			$response = $handler->handle($request);
		}

		// Wrap CSRF failures and error responses too, so no credential-bearing page is cached.
		return $response->withHeader('Cache-Control', 'no-store')
			->withHeader('Referrer-Policy', 'no-referrer')
			->withHeader('X-Content-Type-Options', 'nosniff')
			->withHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; font-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
	}
}
