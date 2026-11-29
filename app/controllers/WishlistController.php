<?php

namespace App\Controllers;

use App\Middleware\CommanderCodyProtection;
use App\Middleware\WishlistAccess;
use App\Models\CommanderCody;
use DI\Container;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteContext;
use Throwable;

final class WishlistController extends BaseController
{
	public function __construct(Container $container)
	{
		$this->container = $container;
	}

	private function itemsWithTags(): Builder
	{
		return DB::table('wishlist_gifts')
			->leftJoin('wishlist_item_tags', 'wishlist_item_tags.item_id', '=', 'wishlist_gifts.id')
			->select('wishlist_gifts.*')
			->selectRaw("COALESCE(wishlist_item_tags.tags, '') AS tags");
	}

	private function parseTags(string $value): array
	{
		$tags = [];
		foreach (preg_split('/[,|]/', $value) as $part) {
			$label = trim($part);
			if ($label !== '') {
				$tags[mb_strtolower($label)] ??= $label;
			}
		}
		return $tags;
	}

	public function index(Request $request, Response $response): Response
	{
		$items = $this->itemsWithTags()->orderBy('category')->orderBy('name')->orderBy('id')->get();
		$hasItems = $items->isNotEmpty();
		$tags = [];
		foreach ($items as $item) {
			// Every category remains discoverable, and custom tags can span categories.
			$item->filter_tags = [mb_strtolower($item->category) => $item->category] + $this->parseTags($item->tags);
			foreach ($item->filter_tags as $key => $label) {
				$tags[$key] ??= ['key' => (string)$key, 'label' => $label, 'count' => 0];
				$tags[$key]['count']++;
			}
		}
		$tagView = $request->getQueryParams()['tag'] ?? '';
		$tagView = is_string($tagView) && isset($tags[$tagView]) ? $tagView : '';
		$activeTag = $tags[$tagView] ?? null;
		if ($activeTag !== null) {
			$items = $items->filter(static fn ($item) => isset($item->filter_tags[$tagView]));
		}
		uasort($tags, static fn ($a, $b) => ($b['key'] === 'safe picks') <=> ($a['key'] === 'safe picks')
			?: $b['count'] <=> $a['count'] ?: strcasecmp($a['label'], $b['label']));
		$topTags = array_slice($tags, 0, 20, true);
		// A directly linked tag stays visible and resettable even if it dropped out of the top 20.
		if ($activeTag !== null && !isset($topTags[$tagView])) {
			array_pop($topTags);
			$topTags[$tagView] = $activeTag;
		}
		$priceBands = [
			'under-25' => 'Under $25',
			'25-50' => '$25 to under $50',
			'50-100' => '$50 to under $100',
			'100-plus' => '$100 and up',
			'unpriced' => 'Price not listed',
		];
		$priceView = $request->getQueryParams()['price'] ?? 'all';
		if (!is_string($priceView) || ($priceView !== 'grouped' && !isset($priceBands[$priceView]))) {
			$priceView = 'all';
		}

		$priceQuery = $priceView === 'all' ? [] : ['price' => $priceView];
		$tagQuery = $activeTag === null ? [] : ['tag' => $tagView];
		$rows = [];
		if ($hasItems) {
			$categoryChips = array_map(static fn ($tag) => [
				'type' => 'tag', 'label' => $tag['label'], 'selected' => $tag['key'] === $tagView,
				'query' => $priceQuery + ['tag' => $tag['key']],
			], array_values($topTags));
			$priceChips = [];
			foreach (['all' => 'All prices'] + $priceBands + ['grouped' => 'Group by price'] as $key => $label) {
				$priceChips[] = [
					'type' => 'price', 'label' => $label, 'selected' => $key === $priceView,
					'query' => $key === 'all' ? $tagQuery : $tagQuery + ['price' => $key],
				];
			}
			$rows = array_chunk($categoryChips, (int)ceil(count($categoryChips) / 2));
			$rows[1] ??= [];
			// Put price chips near the beginning of both rows so they are discoverable on narrow screens.
			array_splice($rows[0], 1, 0, array_slice($priceChips, 0, 4));
			array_splice($rows[1], 1, 0, array_slice($priceChips, 4));
			$index = 0;
			foreach ($rows as $rowIndex => $row) {
				foreach ($row as $chipIndex => $chip) {
					$rows[$rowIndex][$chipIndex] += ['color' => $index % 10, 'delay' => $index * 30];
					$index++;
				}
			}
		}

		$filterView = [
			'has_items' => $hasItems, 'price_query' => $priceQuery, 'tag_query' => $tagQuery,
			'active_tag' => $activeTag, 'filter_rows' => $rows,
		];

		$priceGroups = $priceView === 'all' ? [] : $items->groupBy(static function ($item) {
			// Price notes can contain ranges or targets. The first dollar amount is the listed starting price.
			if (!preg_match('/[$]([0-9]+(?:,[0-9]{3})*(?:[.][0-9]{1,2})?)/', $item->price, $match)) {
				return 'unpriced';
			}
			$amount = (float)str_replace(',', '', $match[1]);
			return match (true) {
				$amount < 25 => 'under-25',
				$amount < 50 => '25-50',
				$amount < 100 => '50-100',
				default => '100-plus',
			};
		})->all();

		if ($priceView !== 'all') {
			$bandsToShow = $priceView === 'grouped' ? $priceBands : [$priceView => $priceBands[$priceView]];
			$groups = [];
			foreach ($bandsToShow as $key => $label) {
				if (isset($priceGroups[$key])) {
					$groups[$label] = $priceGroups[$key];
				}
			}
			return $this->container->get('view')->render($response, 'wishlist.twig', [
				'groups' => $groups,
			] + $filterView);
		}

		$groups = $items->groupBy('category');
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
			'section_comments' => DB::table('wishlist_section_comments')->pluck('comment', 'category'),
		] + $filterView);
	}

	private function manageRoutePrefix(Request $request): string
	{
		return CommanderCodyProtection::isWishlistPath($request->getUri()->getPath()) ? 'wishlist-cody-' : 'wishlist-';
	}

	private function redirectToCody(Request $request, Response $response, string $route, array $data = [], array $query = []): ?Response
	{
		if ($request->getMethod() !== 'GET' || $request->getUri()->getScheme() !== 'https'
			|| $this->manageRoutePrefix($request) !== 'wishlist-' || getenv('WISHLIST_PASSWORD_HASH')
			|| getenv('CODY_ENABLED') !== 'true') {
			return null;
		}
		$destination = RouteContext::fromRequest($request)->getRouteParser()->urlFor('wishlist-cody-' . $route, $data, $query);
		return $response->withHeader('Location', $destination)->withStatus(303);
	}

	private function authenticate(Request $request, Response $response): ?Response
	{
		if ($request->getUri()->getScheme() !== 'https') {
			return $this->responseWithJson($request, $response, ['message' => 'HTTPS required.'], 403);
		}
		if ($this->manageRoutePrefix($request) === 'wishlist-cody-') {
			$state = $_SESSION['cody'] ?? [];
			$codes = CommanderCody::chainCodes();
			// Check the operator role before touching the MFA store, and reuse its existing expiry.
			if ($codes !== null && CommanderCody::sessionRole($state, $codes) === 'write' && ($state['until'] ?? 0) > time()) {
				try {
					if (CommanderCody::sessionMfaVerified($state, $this->container->get(CommanderCody::class)->secret())) {
						return null;
					}
				} catch (Throwable) {
					error_log('Wishlist Commander Cody authentication unavailable');
				}
			}
			if ($request->getMethod() === 'GET') {
				return $this->container->get('view')->render($response->withStatus(403), 'wishlist.twig', [
					'manage' => true, 'manage_locked' => true, 'manage_prefix' => 'wishlist-cody-',
				]);
			}
			return $this->responseWithJson($request, $response, ['message' => 'Unlock Commander Cody as an operator, then reopen Wishlist Manager.'], 403);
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
		if ($redirect = $this->redirectToCody($request, $response, 'manage', $args)) {
			return $redirect;
		}
		if ($denied = $this->authenticate($request, $response)) {
			return $denied;
		}
		$item = isset($args['id']) ? $this->itemsWithTags()->where('wishlist_gifts.id', $args['id'])->first() : null;
		if (isset($args['id']) && !$item) {
			return $this->responseWithJson($request, $response, ['message' => 'Item no longer exists.'], 404);
		}
		return $this->editor($request, $response, (array)$item);
	}

	public function sections(Request $request, Response $response): Response
	{
		$response = $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Frame-Options', 'DENY');
		$categoryQuery = $request->getQueryParams()['category'] ?? null;
		$query = is_string($categoryQuery) ? ['category' => $categoryQuery] : [];
		if ($redirect = $this->redirectToCody($request, $response, 'sections', [], $query)) {
			return $redirect;
		}
		if ($denied = $this->authenticate($request, $response)) {
			return $denied;
		}

		$categories = DB::table('wishlist_gifts')->orderBy('category')->pluck('category')->unique()->values();
		$saving = $request->getMethod() === 'POST';
		$body = $saving ? (array)$request->getParsedBody() : $request->getQueryParams();
		$category = $body['category'] ?? ($saving ? null : $categories->first());
		if (($category !== null || $saving) && !$categories->containsStrict($category)) {
			return $this->responseWithJson($request, $response, ['message' => 'Choose an existing wishlist section.'], 422);
		}

		$comments = DB::table('wishlist_section_comments');
		$saved = $category === null ? null : (clone $comments)->where('category', $category)->first();
		$comment = $saved->comment ?? '';
		$revision = $saved->revision ?? 0;
		$error = null;
		if ($saving) {
			$draft = $body['comment'] ?? null;
			$previous = filter_var($body['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
			if (!is_string($draft) || mb_strlen(trim($draft)) > 500 || $previous === false) {
				$error = $previous === false ? 'Reopen this section before saving.' : 'Enter a comment of up to 500 characters.';
				$comment = is_string($draft) ? $draft : $comment;
				$revision = $previous === false ? '' : $previous;
				$response = $response->withStatus(422);
			} else {
				$draft = trim($draft);
				// Keep a revision even when clearing a comment, so an older form cannot restore it.
				$changed = $previous === 0
					? $comments->insertOrIgnore(['category' => $category, 'comment' => $draft, 'revision' => 1])
					: $comments->where('category', $category)->where('revision', $previous)
						->update(['comment' => $draft, 'revision' => $previous + 1]);
				if ($changed) {
					$destination = RouteContext::fromRequest($request)->getRouteParser()->urlFor($this->manageRoutePrefix($request) . 'sections', [], ['category' => $category]);
					return $response->withHeader('Location', $destination)->withStatus(303);
				}
				$error = 'This comment changed. Reopen the section to see the latest version.';
				$comment = $draft;
				$revision = $previous;
				$response = $response->withStatus(409);
			}
		}

		return $this->container->get('view')->render($response, 'wishlist.twig', [
			'manage' => true, 'manage_prefix' => $this->manageRoutePrefix($request), 'section_editor' => true, 'categories' => $categories, 'category' => $category,
			'comment' => $comment, 'revision' => $revision, 'comment_error' => $error,
			'csrf_name' => $request->getAttribute('csrf_name'), 'csrf_value' => $request->getAttribute('csrf_value'),
		]);
	}

	private function editor(Request $request, Response $response, array $item, array $errors = []): Response
	{
		$items = DB::table('wishlist_gifts')->orderBy('category')->orderBy('name')->get(['id', 'category', 'name']);
		return $this->container->get('view')->render($response, 'wishlist.twig', [
			'manage' => true, 'manage_prefix' => $this->manageRoutePrefix($request), 'item' => $item, 'items' => $items, 'errors' => $errors,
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
				return $this->responseWithJson($request, $response, ['items' => $this->itemsWithTags()->orderBy('wishlist_gifts.id')->get()]);
			}
			$item = $this->itemsWithTags()->where('wishlist_gifts.id', $id)->first();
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
		$tags = null;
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
			if (array_key_exists('tags', $body)) {
				$draft = is_string($body['tags']) ? $body['tags'] : '';
				if (!is_string($body['tags']) || mb_strlen($draft) > 500 || !mb_check_encoding($draft, 'UTF-8')) {
					$errors['tags'] = 'Enter tags using up to 500 characters total.';
				} else {
					$labels = $this->parseTags($draft);
					if (count($labels) > 20 || array_filter($labels, static fn ($tag) => mb_strlen($tag) > 40)) {
						$errors['tags'] = 'Enter up to 20 tags of up to 40 characters each.';
					} else {
						$tags = implode(',', $labels);
					}
				}
			}
			if ($errors) {
				$draftTags = array_key_exists('tags', $body)
					? (is_string($body['tags']) ? $body['tags'] : '')
					: ($id === null ? '' : DB::table('wishlist_item_tags')->where('item_id', $id)->value('tags'));
				return $json ? $this->responseWithJson($request, $response, ['errors' => $errors], 422)
					: $this->editor($request, $response->withStatus(422), $values + ['id' => $id, 'revision' => $body['revision'] ?? '', 'tags' => $draftTags], $errors);
			}
			$values['category'] = $values['category'] === '' ? 'Uncategorized' : $values['category'];
		}
		$previous = $id === null ? 0 : filter_var($body['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($previous === false) {
			return $this->responseWithJson($request, $response, ['message' => 'Supply the current item revision.'], 422);
		}
		$status = $id === null ? 201 : 200;
		$revision = $previous + 1;
		// Commit tags with the revision-checked item write so a stale form cannot overwrite or orphan them.
		$id = DB::connection()->transaction(static function () use ($id, $previous, $revision, $action, $values, $tags) {
			if ($id === null) {
				$id = DB::table('wishlist_gifts')->insertGetId($values);
			} else {
				$row = DB::table('wishlist_gifts')->where('id', $id)->where('revision', $previous);
				$changed = $action === 'remove' ? $row->delete() : $row->update($values + ['revision' => $revision]);
				if (!$changed) {
					return null;
				}
			}
			if ($action === 'remove' || $tags === '') {
				DB::table('wishlist_item_tags')->where('item_id', $id)->delete();
			} elseif ($tags !== null) {
				DB::table('wishlist_item_tags')->upsert([['item_id' => $id, 'tags' => $tags]], ['item_id'], ['tags']);
			}
			return $id;
		});
		if ($id === null) {
			return $this->responseWithJson($request, $response, ['message' => 'Item changed or was removed. Reopen the wishlist.'], 409);
		}
		if ($json) {
			$result = $action === 'remove' ? ['removed' => (int)$id] : ['id' => (int)$id, 'revision' => $revision];
			return $this->responseWithJson($request, $response, $result, $status);
		}
		$destination = RouteContext::fromRequest($request)->getRouteParser()->urlFor($this->manageRoutePrefix($request) . 'manage');
		return $response->withHeader('Location', $destination)->withStatus(303);
	}
}
