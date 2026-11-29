<?php

use App\Controllers\HomeController;
use App\Controllers\ContactController;
use App\Controllers\ProjectController;
use App\Controllers\SpotifyController;
use App\Controllers\InterfaceController;
use App\Controllers\SiteListenerController;
use App\Middleware\FormValidation\SetFormSpam;
use App\Middleware\FormValidation\CheckFormSpam;

// These diagnostic endpoints disclose operational details and must never be registered in production.
if (in_array(getenv('ENVIRONMENT'), ['assembly', 'staging'], true)) {
	$app->get('/debug/', InterfaceController::class . ':getDebugPage')->setName('debug');
	$app->get('/test/', InterfaceController::class . ':getTestPage')->setName('test');
}

// ----------------------------------------------
// HOME
// ----------------------------------------------
$app->get('/', HomeController::class . ':getHomePage')->setName('home');
$app->get('/about', HomeController::class . ':getAboutPage')->setName('about-get');
$app->get('/faq', HomeController::class . ':getFaqPage')->setName('faq-get');
$app->get('/experience', HomeController::class . ':getExperiencePage')->setName('experience-get');
$app->get('/style', HomeController::class . ':getStylePage')->setName('style-get');

$app->get('/portfolio/{descriptor}', ProjectController::class . ':getProjectPage')->setName('project');

$app->get('/links', HomeController::class . ':getLinksPage')->setName('links-get');

$app->get('/wishlist', \App\Controllers\WishlistController::class . ':index')->setName('wishlist');
$app->get('/wishlist/manage[/{id:[0-9]+}]', \App\Controllers\WishlistController::class . ':manage')
	->setName('wishlist-manage');
$app->map(['GET', 'POST'], '/wishlist/manage/sections', \App\Controllers\WishlistController::class . ':sections')
	->setName('wishlist-sections');
$app->map(['GET', 'POST'], '/wishlist/manage/api/items[/{id:[0-9]+}]', \App\Controllers\WishlistController::class . ':api')
	->setName('wishlist-api');

// ----------------------------------------------
// SOCIAL PAGE
// ----------------------------------------------
$app->get('/social', function ($request, $response, $args) {
	return $this->view->render($response, 'social.twig', []);
})->setName('social');

// ----------------------------------------------
// CONTACT PAGE
// ----------------------------------------------
$app->get('/contact-me', ContactController::class . ':getContactPage')
	->setName('contact-get')
	->add(new SetFormSpam($container));

$app->post('/contact/{hash}', ContactController::class . ':postContactPage')
	->setName('contact-post')
	->add(new CheckFormSpam($container));

// Spotify authorization is an operator-only maintenance flow. Staging must also
// have access controls outside the application whenever this explicit opt-in is enabled.
if (
	in_array(getenv('ENVIRONMENT'), ['assembly', 'staging'], true) &&
	getenv('SPOTIFY_AUTH_ENABLED') === 'true'
) {
	$app->get('/spotify', SpotifyController::class . ':getSpotifyAuth')
		->setName('spotify-get');
}

$app->get('/api/listen', SiteListenerController::class . ':getResponseFromSite')
	->setName('api-site-listen-get');

// Disabled until dedicated credentials, database and MFA guard are provisioned.
if (getenv('CODY_ENABLED') === 'true') {
	$app->map(['GET', 'POST'], '/commandercody[/]', \App\Controllers\CommanderCodyController::class . ':console')
		->setName('commander-cody');
	$app->get('/commandercody/wishlist[/{id:[0-9]+}]', \App\Controllers\WishlistController::class . ':manage')
		->setName('wishlist-cody-manage');
	$app->map(['GET', 'POST'], '/commandercody/wishlist/sections', \App\Controllers\WishlistController::class . ':sections')
		->setName('wishlist-cody-sections');
	$app->post('/commandercody/wishlist/items[/{id:[0-9]+}]', \App\Controllers\WishlistController::class . ':api')
		->setName('wishlist-cody-api');
}
