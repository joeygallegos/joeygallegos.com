<?php

namespace App\Middleware;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Csrf\Guard;

final class WishlistAccess
{
	public function __construct(private Guard $csrf) {}

	public function __invoke(Request $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// An explicit agent token substitutes for CSRF only on the item API. Browser logins still need both checks.
		return self::isAgent($request) ? $handler->handle($request) : $this->csrf->process($request, $handler);
	}

	public static function isAgent(Request $request): bool
	{
		$token = getenv('WISHLIST_API_TOKEN');
		return $request->getUri()->getScheme() === 'https'
			&& preg_match('~^/wishlist/manage/api/items(?:/[0-9]+)?$~D', $request->getUri()->getPath())
			&& is_string($token) && strlen($token) >= 32
			&& hash_equals('Bearer ' . $token, $request->getHeaderLine('Authorization'));
	}
}
