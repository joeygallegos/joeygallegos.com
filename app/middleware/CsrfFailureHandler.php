<?php

namespace App\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CsrfFailureHandler
{
	public function __construct(private ResponseFactoryInterface $responseFactory) {}

	public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		if (CommanderCodyProtection::isConsolePath($request->getUri()->getPath()) &&
			str_contains($request->getHeaderLine('Accept'), 'application/json')) {
			// Guard has generated a replacement pair. Recover stale tabs without retrying commands.
			$response = $this->responseFactory->createResponse(409);
			$response->getBody()->write((string)json_encode([
				'ok' => false, 'message' => 'Stale or invalid request. Review before trying again.',
				'csrf' => ['csrf_name' => $request->getAttribute('csrf_name'), 'csrf_value' => $request->getAttribute('csrf_value')],
				'post_token' => $_SESSION['cody']['post_token'] ?? '',
			]));
			return $response->withHeader('Content-Type', 'application/json');
		}
		$response = $this->responseFactory->createResponse(400);
		// Keep this response independent of submitted values so rejected credentials can never be reflected.
		$response->getBody()->write(
			'<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Session expired</title></head>' .
			'<body><main><h1>Session expired</h1><p role="alert">Refresh the page and try again.</p></main></body></html>'
		);

		return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
	}
}
