<?php

namespace App\Controllers;

use App\Middleware\WishlistAccess;
use DI\Container;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteContext;

final class WishlistController extends BaseController
{
	public function __construct(Container $container)
	{
		$this->container = $container;
	}

	public function index(Request $request, Response $response): Response
	{
		$groups = DB::table('wishlist_gifts')->orderBy('category')->orderBy('name')->orderBy('id')->get()->groupBy('category');
		$sectionOrder = require __DIR__ . '/../config/wishlist-section-order.php';
		$orderedGroups = [];
		foreach ($sectionOrder as $category) {
			if ($groups->has($category)) {
				$orderedGroups[$category] = $groups->get($category);
			}
		}
		// Categories outside the configured order keep the database's alphabetical ordering.
		return $this->container->get('view')->render($response, 'wishlist.twig', [
			'groups' => $orderedGroups + $groups->all(),
		]);
	}

	private function authenticate(Request $request, Response $response): ?Response
	{
		if ($request->getUri()->getScheme() !== 'https') {
			return $this->responseWithJson($request, $response, ['message' => 'HTTPS required.'], 403);
		}
		if (WishlistAccess::isAgent($request)) {
			return null;
		}
		$header = $request->getHeaderLine('Authorization');
		$login = str_starts_with($header, 'Basic ') ? base64_decode(substr($header, 6), true) : false;
		$hash = getenv('WISHLIST_PASSWORD_HASH');
		// An empty password hash disables browser login until the owner configures a password.
		if ($login !== false && str_starts_with($login, 'wishlist:') && $hash && password_verify(substr($login, 9), $hash)) {
			return null;
		}
		return $this->responseWithJson($request, $response, ['message' => 'Wishlist login required.'], 401)
			->withHeader('WWW-Authenticate', 'Basic realm="Wishlist", charset="UTF-8"');
	}

	public function manage(Request $request, Response $response, array $args): Response
	{
		$response = $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Frame-Options', 'DENY');
		if ($denied = $this->authenticate($request, $response)) {
			return $denied;
		}
		$item = isset($args['id']) ? DB::table('wishlist_gifts')->find($args['id']) : null;
		if (isset($args['id']) && !$item) {
			return $this->responseWithJson($request, $response, ['message' => 'Item no longer exists.'], 404);
		}
		return $this->editor($request, $response, (array)$item);
	}

	private function editor(Request $request, Response $response, array $item, array $errors = []): Response
	{
		$items = DB::table('wishlist_gifts')->orderBy('category')->orderBy('name')->get(['id', 'category', 'name']);
		return $this->container->get('view')->render($response, 'wishlist.twig', [
			'manage' => true, 'item' => $item, 'items' => $items, 'errors' => $errors,
			'categories' => $items->pluck('category')->unique(),
			'csrf_name' => $request->getAttribute('csrf_name'), 'csrf_value' => $request->getAttribute('csrf_value'),
		]);
	}

	public function api(Request $request, Response $response, array $args): Response
	{
		$response = $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Frame-Options', 'DENY');
		if ($denied = $this->authenticate($request, $response)) {
			return $denied;
		}
		$id = $args['id'] ?? null;
		if ($request->getMethod() === 'GET') {
			if ($id === null) {
				return $this->responseWithJson($request, $response, ['items' => DB::table('wishlist_gifts')->orderBy('id')->get()]);
			}
			$item = DB::table('wishlist_gifts')->find($id);
			return $this->responseWithJson($request, $response, $item ? ['item' => $item] : ['message' => 'Item no longer exists.'], $item ? 200 : 404);
		}

		// The editor submits a regular HTML form to this endpoint. Agents submit JSON.
		$json = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) === 'application/json';
		$body = $json ? json_decode((string)$request->getBody(), true) : $request->getParsedBody();
		if (!is_array($body)) {
			return $this->responseWithJson($request, $response, ['message' => 'Send an item object.'], 400);
		}
		$action = $body['action'] ?? 'save';
		if ($action !== 'save' && !($action === 'remove' && $id !== null)) {
			return $this->responseWithJson($request, $response, ['message' => 'Unknown item action.'], 400);
		}
		$values = [];
		$errors = [];
		if ($action === 'save') {
			foreach (['name' => 200, 'category' => 100, 'price' => 80, 'subtitle' => 240, 'note' => 1000, 'product_url' => 2048, 'image_url' => 2048] as $field => $limit) {
				// Existing clients may omit the subtitle and note. An explicit empty string clears either field.
				if (in_array($field, ['subtitle', 'note'], true) && $id !== null && !array_key_exists('note', $body)) {
					continue;
				}
				$value = array_key_exists($field, $body) && in_array($field, ['subtitle', 'note'], true) ? $body[$field] : ($body[$field] ?? '');
				$values[$field] = is_string($value) ? trim($value) : '';
				if (!is_string($value) || mb_strlen($values[$field]) > $limit) {
					$errors[$field] = "Enter up to $limit characters.";
				}
			}
			if ($values['name'] === '') {
				$errors['name'] = 'Enter an item name.';
			}
			foreach (['product_url', 'image_url'] as $field) {
				$url = $values[$field];
				if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($url), 'https://')
					|| str_contains($url, '\\') || parse_url($url, PHP_URL_USER) !== null)) {
					$errors[$field] = 'Enter a full HTTPS link.';
				}
			}
			if ($errors) {
				return $json ? $this->responseWithJson($request, $response, ['errors' => $errors], 422)
					: $this->editor($request, $response->withStatus(422), $values + ['id' => $id, 'revision' => $body['revision'] ?? ''], $errors);
			}
			$values['category'] = $values['category'] === '' ? 'Uncategorized' : $values['category'];
		}
		if ($id === null) {
			$id = DB::table('wishlist_gifts')->insertGetId($values);
			$revision = 1;
			$status = 201;
		} else {
			// Compare and update in one query so stale browser tabs and agents cannot overwrite newer edits.
			$previous = filter_var($body['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($previous === false) {
				return $this->responseWithJson($request, $response, ['message' => 'Supply the current item revision.'], 422);
			}
			$row = DB::table('wishlist_gifts')->where('id', $id)->where('revision', $previous);
			$revision = $previous + 1;
			$changed = $action === 'remove' ? $row->delete() : $row->update($values + ['revision' => $revision]);
			if (!$changed) {
				return $this->responseWithJson($request, $response, ['message' => 'Item changed or was removed. Reopen the wishlist.'], 409);
			}
			$status = 200;
		}
		if ($json) {
			$result = $action === 'remove' ? ['removed' => (int)$id] : ['id' => (int)$id, 'revision' => $revision];
			return $this->responseWithJson($request, $response, $result, $status);
		}
		$destination = RouteContext::fromRequest($request)->getRouteParser()->urlFor('wishlist-manage');
		return $response->withHeader('Location', $destination)->withStatus(303);
	}
}
