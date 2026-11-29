<?php

use DI\Container;
use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\TestCase;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

final class WishlistTest extends TestCase
{
	public function testOwnerAndVisitorWorkflow(): void
	{
		if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('Enable pdo_sqlite for the isolated wishlist workflow test.');
		}
		$db = new DB();
		$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
		$db->setAsGlobal();
		DB::connection()->statement("CREATE TABLE wishlist_gifts (id INTEGER PRIMARY KEY, category TEXT, name TEXT, price TEXT, product_url TEXT, image_url TEXT, subtitle TEXT DEFAULT '', note TEXT DEFAULT '', revision INTEGER DEFAULT 1)");

		DB::connection()->statement("CREATE TABLE wishlist_section_comments (category TEXT PRIMARY KEY, comment TEXT NOT NULL, revision INTEGER NOT NULL)");

		DB::connection()->statement("CREATE TABLE wishlist_item_tags (item_id INTEGER PRIMARY KEY, tags TEXT NOT NULL)");

		$container = new Container();
		$container->set('contactFormLogger', new stdClass());
		$container->set('randomGenerator', new class { public function generateString() { return 'test'; } });
		AppFactory::setContainer($container);
		$app = AppFactory::create();
		$codyEnvironment = [];
		foreach (['CODY_ENABLED' => 'true', 'CODY_WRITE_NONCE' => 'test-operator', 'CODY_READ_NONCE' => 'test-observer'] as $key => $value) {
			$codyEnvironment[$key] = getenv($key);
			putenv($key . '=' . $value);
		}
		$cody = new class extends \App\Models\CommanderCody {
			public string|false $testSecret = 'test-authenticator-secret';
			public function __construct() {}
			public function secret(): string|false { return $this->testSecret; }
		};
		$container->set(\App\Models\CommanderCody::class, $cody);
		require dirname(__DIR__, 2) . '/app/routes.php';
		$view = Twig::create(dirname(__DIR__, 2) . '/app/views');
		$container->set('view', $view);
		$app->add(TwigMiddleware::create($app, $view));
		$tokens = [];
		$app->add(new \App\Middleware\WishlistAccess(new Guard($app->getResponseFactory(), 'csrf', $tokens)));
		$app->add(new \App\Middleware\CommanderCodyProtection());
		$previousSession = $_SESSION ?? [];
		$_SESSION = [];
		$send = static function ($method, $path, $body = [], $owner = true) use ($app) {
			$request = (new ServerRequestFactory())->createServerRequest($method, 'https://example.test' . (str_starts_with($path, '/commandercody/') ? '' : '/wishlist') . $path,
				[]);
			if ($owner) {
				$request = $request->withHeader('Authorization', 'Basic ' . base64_encode('wishlist:test-password'));
			}
			parse_str($request->getUri()->getQuery(), $query);
			return $app->handle($request->withQueryParams($query)->withParsedBody($body));
		};
		// Read the actual form tokens so every mutation exercises the application's one-use CSRF contract.
		$post = static function ($path, $body) use ($send) {
			$html = (string)$send('GET', $path)->getBody();
			foreach (['csrf_name', 'csrf_value'] as $key) {
				self::assertSame(1, preg_match('/name="' . $key . '" value="([^"]+)"/', $html, $match));
				$body[$key] = $match[1];
			}
			self::assertSame(1, preg_match('/<form method="post" action="([^"]+)"/', $html, $match));
			return $send('POST', substr($match[1], strlen('/wishlist')), $body);
		};

		$previousToken = getenv('WISHLIST_API_TOKEN');
		$token = bin2hex(random_bytes(24));
		putenv('WISHLIST_API_TOKEN=' . $token);
		$original = getenv('WISHLIST_PASSWORD_HASH');
		putenv('WISHLIST_PASSWORD_HASH=' . password_hash('test-password', PASSWORD_BCRYPT, ['cost' => 4]));
		try {
			self::assertSame(401, $send('GET', '/manage', [], false)->getStatusCode());
			self::assertSame(400, $send('POST', '/manage/api/items', ['action' => 'save'])->getStatusCode());
			self::assertSame(422, $post('/manage', ['action' => 'save', 'image_url' => 'file:///tmp/photo'])->getStatusCode());
			$item = ['action' => 'save', 'name' => 'Salt & Pepper', 'category' => 'Kitchen', 'price' => 'Around $25', 'subtitle' => 'For the kitchen', 'note' => "For dinner\nwith <friends>",
				'product_url' => 'https://example.test/shop', 'image_url' => 'https://example.test/photo.jpg', 'tags' => ' Seasoning | Gift, seasoning '];
			self::assertSame(303, $post('/manage', $item)->getStatusCode());
			DB::table('wishlist_gifts')->insert(['name' => 'Gift card', 'category' => 'Safe Picks', 'price' => '', 'product_url' => '']);
			DB::table('wishlist_gifts')->insert(['name' => 'Field guide', 'category' => 'Books', 'price' => '', 'product_url' => '']);
			DB::table('wishlist_item_tags')->insert(['item_id' => 3, 'tags' => 'Gift']);
			$public = (string)$send('GET', '', [], false)->getBody();
			self::assertSame(4, preg_match_all('~<div class="tag-row">(.*?)</div>~s', $public, $rows));
			self::assertSame(1, substr_count($public, 'class="tag-divider"'));
			self::assertMatchesRegularExpression('~data-filter="tag"(?:(?!data-filter).)*<span class="tag-divider" aria-hidden="true"></span>\s*<div class="tag-row">\s*<a[^>]*data-filter="price"~s', $public);
			foreach (['tag', 'tag', 'price', 'price'] as $index => $type) {
				preg_match_all('~data-filter="([^"]+)"~', $rows[1][$index], $filters);
				self::assertSame([$type], array_values(array_unique($filters[1])));
			}
			self::assertSame('Seasoning,Gift', DB::table('wishlist_item_tags')->where('item_id', 1)->value('tags'));
			self::assertStringContainsString('tag=safe+picks', $public);
			$tagged = (string)$send('GET', '?tag=gift', [], false)->getBody();
			self::assertStringContainsString('<h3>Salt &amp; Pepper</h3>', $tagged);
			self::assertStringContainsString('<h3>Field guide</h3>', $tagged);
			self::assertStringNotContainsString('<h3>Gift card</h3>', $tagged);
			self::assertSame(2, substr_count($tagged, 'data-selected="true"'));
			self::assertStringNotContainsString('class="price-filter"', $tagged);
			self::assertSame(7, substr_count($tagged, 'data-filter="price"'));
			self::assertStringContainsString('href="/wishlist?tag=gift" data-filter="price" data-selected="true"', $tagged);
			self::assertStringContainsString('href="/wishlist?tag=gift&amp;price=grouped" data-filter="price"', $tagged);
			$tagPrice = (string)$send('GET', '?tag=gift&price=25-50', [], false)->getBody();
			self::assertStringContainsString('<h3>Salt &amp; Pepper</h3>', $tagPrice);
			self::assertStringNotContainsString('<h3>Field guide</h3>', $tagPrice);
			self::assertStringContainsString('class="tag-reset" href="/wishlist?price=25-50"', $tagPrice);
			self::assertStringContainsString('price=25-50&amp;tag=kitchen', $tagPrice);
			self::assertStringContainsString('href="/wishlist?tag=gift&amp;price=25-50" data-filter="price" data-selected="true"', $tagPrice);
			self::assertStringContainsString('No gifts match this tag and price range', (string)$send('GET', '?tag=gift&price=100-plus', [], false)->getBody());
			self::assertStringContainsString('<h3>Field guide</h3>', (string)$send('GET', '?tag[]=gift', [], false)->getBody());
			self::assertStringContainsString('value="Seasoning,Gift"', (string)$send('GET', '/manage/1')->getBody());
			self::assertSame(422, $post('/manage/1', ['name' => 'Salt & Pepper', 'revision' => '1', 'tags' => str_repeat('x', 41)])->getStatusCode());
			DB::table('wishlist_item_tags')->where('item_id', 3)->update(['tags' => implode(',', array_map(static fn ($i) => 'Extra ' . $i, range(1, 20)))]);
			self::assertSame(20, substr_count((string)$send('GET', '', [], false)->getBody(), 'data-filter="tag"'));
			$outsideTop = (string)$send('GET', '?tag=seasoning', [], false)->getBody();
			self::assertSame(20, substr_count($outsideTop, 'data-filter="tag"'));
			self::assertSame(2, substr_count($outsideTop, 'data-selected="true"'));
			DB::table('wishlist_item_tags')->where('item_id', 3)->delete();
			self::assertMatchesRegularExpression('~<h2>Safe Picks</h2>.*<h2>Books</h2>.*<h2>Kitchen</h2>~s', $public);
			$grouped = (string)$send('GET', '?price=grouped', [], false)->getBody();
			self::assertMatchesRegularExpression('~<h2>[$]25 to under [$]50</h2>.*Salt &amp; Pepper.*<h2>Price not listed</h2>~s', $grouped);
			$filtered = (string)$send('GET', '?price=25-50', [], false)->getBody();
			self::assertStringContainsString('Salt &amp; Pepper', $filtered);
			self::assertStringNotContainsString('<h3>Gift card</h3>', $filtered);
			self::assertStringContainsString('No gifts in this price range', (string)$send('GET', '?price=100-plus', [], false)->getBody());
			self::assertStringContainsString('<h2>Safe Picks</h2>', (string)$send('GET', '?price[]=grouped', [], false)->getBody());
			$sectionsPath = '/manage/sections?category=Kitchen';
			self::assertSame(401, $send('GET', $sectionsPath, [], false)->getStatusCode());
			self::assertSame(400, $send('POST', '/manage/sections', ['category' => 'Kitchen', 'comment' => 'No token'])->getStatusCode());
			$sectionComment = ['category' => 'Kitchen', 'comment' => 'Only these <items>', 'revision' => '0'];
			self::assertSame(422, $post($sectionsPath, array_replace($sectionComment, ['category' => 'Missing']))->getStatusCode());
			self::assertSame(422, $post($sectionsPath, array_replace($sectionComment, ['comment' => str_repeat('x', 501)]))->getStatusCode());
			$savedComment = $post($sectionsPath, $sectionComment);
			self::assertSame(303, $savedComment->getStatusCode());
			self::assertSame('/wishlist/manage/sections?category=Kitchen', $savedComment->getHeaderLine('Location'));
			self::assertMatchesRegularExpression('~<h2>Kitchen</h2>\s*<blockquote[^>]+>.*Only these &lt;items&gt;.*<h3>Salt &amp; Pepper</h3>~s', (string)$send('GET', '', [], false)->getBody());
			self::assertStringNotContainsString('Only these', (string)$send('GET', '?price=grouped', [], false)->getBody());
			self::assertStringContainsString('Only these &lt;items&gt;', (string)$send('GET', $sectionsPath)->getBody());
			self::assertSame(409, $post($sectionsPath, $sectionComment)->getStatusCode());
			self::assertSame(303, $post($sectionsPath, array_replace($sectionComment, ['comment' => '', 'revision' => '1']))->getStatusCode());
			self::assertStringNotContainsString('section-quote', (string)$send('GET', '', [], false)->getBody());
			self::assertSame(409, $post($sectionsPath, array_replace($sectionComment, ['revision' => '1']))->getStatusCode());
			DB::table('wishlist_gifts')->whereIn('category', ['Safe Picks', 'Books'])->delete();
			foreach (['Kitchen', 'Salt &amp; Pepper', 'Around $25', 'For the kitchen', 'Why I want this', 'with &lt;friends&gt;', 'href="https://example.test/shop"', 'src="https://example.test/photo.jpg"'] as $expected) {
				self::assertStringContainsString($expected, $public);
			}
			self::assertSame(303, $post('/manage/1', ['action' => 'save', 'name' => 'New idea', 'revision' => '1'])->getStatusCode());
			self::assertSame('Seasoning,Gift', DB::table('wishlist_item_tags')->where('item_id', 1)->value('tags'));
			self::assertStringContainsString('Uncategorized', (string)$send('GET', '')->getBody());
			self::assertStringContainsString('with &lt;friends&gt;', (string)$send('GET', '/manage/1')->getBody());
			self::assertSame(422, $post('/manage/1', ['name' => 'New idea', 'revision' => '2', 'note' => str_repeat('x', 1001)])->getStatusCode());
			self::assertSame(303, $post('/manage/1', ['name' => 'New idea', 'revision' => '2', 'note' => ''])->getStatusCode());
			self::assertStringNotContainsString('with &lt;friends&gt;', (string)$send('GET', '')->getBody());
			self::assertSame(409, $post('/manage/1', ['action' => 'remove', 'revision' => '1'])->getStatusCode());
			self::assertSame(303, $post('/manage/1', ['action' => 'remove', 'revision' => '3'])->getStatusCode());
			self::assertSame(404, $send('GET', '/manage/1')->getStatusCode());
			self::assertSame(0, DB::table('wishlist_item_tags')->count());
			self::assertStringContainsString('Check back soon', (string)$send('GET', '')->getBody());

			$request = (new ServerRequestFactory())->createServerRequest('POST', 'https://example.test/wishlist/manage/api/items')
				->withHeader('Content-Type', 'application/json')
				->withHeader('Authorization', 'Bearer ' . $token);
			$request->getBody()->write(json_encode(['name' => 'Agent gift', 'note' => 'For a project']));
			self::assertSame(400, $app->handle($request->withoutHeader('Authorization'))->getStatusCode());
			$result = $app->handle($request);
			self::assertSame(201, $result->getStatusCode());
			self::assertSame(1, json_decode((string)$result->getBody(), true)['revision']);
			$list = $app->handle($request->withMethod('GET'));
			self::assertSame('Agent gift', json_decode((string)$list->getBody(), true)['items'][0]['name']);
			self::assertSame('For a project', json_decode((string)$list->getBody(), true)['items'][0]['note']);
			self::assertStringContainsString('Agent gift', (string)$send('GET', '')->getBody());
			putenv('WISHLIST_PASSWORD_HASH');
			$editorPath = '/commandercody/wishlist';
			$redirect = $send('GET', '/manage/1?nonce=never-forward', [], false);
			self::assertSame(303, $redirect->getStatusCode());
			self::assertSame($editorPath . '/1', $redirect->getHeaderLine('Location'));
			self::assertSame($editorPath . '/sections?category=Uncategorized', $send('GET', '/manage/sections?category=Uncategorized', [], false)->getHeaderLine('Location'));

			$locked = $send('GET', $editorPath . '?nonce=test-operator', [], false);
			self::assertSame(403, $locked->getStatusCode());
			self::assertSame('no-store', $locked->getHeaderLine('Cache-Control'));
			self::assertSame('no-referrer', $locked->getHeaderLine('Referrer-Policy'));
			self::assertStringContainsString('verify your authenticator code', (string)$locked->getBody());
			self::assertStringNotContainsString('Agent gift', (string)$locked->getBody());

			$_SESSION['cody'] = ['role' => 'read', 'credential' => hash('sha256', 'test-observer'),
				'until' => time() + 600, 'mfa_binding' => hash('sha256', $cody->testSecret)];
			self::assertSame(403, $send('GET', $editorPath, [], false)->getStatusCode());
			$_SESSION['cody']['role'] = 'write';
			$_SESSION['cody']['credential'] = hash('sha256', 'test-operator');
			$deadline = $_SESSION['cody']['until'];
			$editor = $send('GET', $editorPath, [], false);
			self::assertSame(200, $editor->getStatusCode());
			$html = (string)$editor->getBody();
			self::assertStringContainsString('action="/commandercody/wishlist/items"', $html);
			self::assertStringContainsString('Agent gift', $html);
			self::assertSame(400, $send('POST', $editorPath . '/items', ['name' => 'No CSRF token'], false)->getStatusCode());
			$codyPost = static function ($html, $path, $fields) use ($send) {
				foreach (['csrf_name', 'csrf_value'] as $key) {
					self::assertSame(1, preg_match('/name="' . $key . '" value="([^"]+)"/', $html, $match));
					$fields[$key] = $match[1];
				}
				return $send('POST', $path, $fields, false);
			};
			$saved = $codyPost($html, $editorPath . '/items', ['name' => 'Cody gift', 'category' => 'Kitchen']);
			self::assertSame(303, $saved->getStatusCode());
			self::assertSame($editorPath, $saved->getHeaderLine('Location'));
			$sections = $send('GET', $editorPath . '/sections?category=Kitchen', [], false);
			self::assertSame(200, $sections->getStatusCode());
			$saved = $codyPost((string)$sections->getBody(), $editorPath . '/sections', ['category' => 'Kitchen', 'comment' => 'Shared sign-in', 'revision' => '2']);
			self::assertSame(303, $saved->getStatusCode());
			self::assertSame($editorPath . '/sections?category=Kitchen', $saved->getHeaderLine('Location'));
			self::assertSame($deadline, $_SESSION['cody']['until']);
			self::assertSame(401, $send('GET', '/manage/api/items', [], false)->getStatusCode());
			$_SESSION['cody']['until'] = time();
			self::assertSame(403, $send('GET', $editorPath, [], false)->getStatusCode());
			$_SESSION['cody']['until'] = $deadline;
			$cody->testSecret = 'rotated-authenticator';
			self::assertSame(403, $send('GET', $editorPath, [], false)->getStatusCode());
			$cody->testSecret = 'test-authenticator-secret';
			putenv('CODY_WRITE_NONCE=rotated-operator');
			self::assertSame(403, $send('GET', $editorPath, [], false)->getStatusCode());
		} finally {
			$_SESSION = $previousSession;
			foreach ($codyEnvironment as $key => $value) {
				putenv($value === false ? $key : $key . '=' . $value);
			}
			putenv($previousToken === false ? 'WISHLIST_API_TOKEN' : 'WISHLIST_API_TOKEN=' . $previousToken);
			putenv($original === false ? 'WISHLIST_PASSWORD_HASH' : 'WISHLIST_PASSWORD_HASH=' . $original);
		}
	}
}
