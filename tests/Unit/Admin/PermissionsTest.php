<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Admin;

use Pollora\MeiliScout\Admin\Rest\ConfigController;
use Pollora\MeiliScout\Admin\Rest\ContentController;
use Pollora\MeiliScout\Admin\Rest\IndexationController;
use Pollora\MeiliScout\Admin\Rest\OverviewController;
use Pollora\MeiliScout\Admin\Rest\SearchPreviewController;
use Pollora\MeiliScout\Admin\Rest\SettingsController;
use Pollora\MeiliScout\Admin\Rest\SetupController;
use Pollora\MeiliScout\Listings\Admin\ListingsController;
use Pollora\MeiliScout\Listings\Admin\SeoRulesController;
use Pollora\MeiliScout\Listings\Transport\RestController as ListingsRest;
use Pollora\MeiliScout\Suggest\Admin\SuggestController;
use Pollora\MeiliScout\Suggest\Transport\RestController as SuggestRest;

afterEach(function () {
    $GLOBALS['capabilities'] = [];
});

/**
 * @return array<string, array{callback: mixed, permission: callable, args: array<string, mixed>}> By "METHOD path"
 */
function registeredRoutes(): array
{
    $routes = [];

    foreach (wpCalls('register_rest_route') as [$namespace, $path, $options]) {
        expect($namespace)->toBe('meiliscout/v1');
        $routes["{$options['methods']} {$path}"] = ['callback' => $options['callback'], 'permission' => $options['permission_callback'], 'args' => $options['args'] ?? []];
    }

    return $routes;
}

dataset('admin controllers', [
    'config' => [ConfigController::class, [
        'GET /config/sections' => 'sections',
        'POST /config/export' => 'export',
        'POST /config/import/preview' => 'preview',
        'POST /config/import/apply' => 'apply',
    ]],
    'content' => [ContentController::class, [
        'GET /content' => 'show',
        'POST /content' => 'update',
        'GET /meta-keys' => 'metaKeys',
        'POST /content/weights/preview' => 'previewWeights',
        'GET /content/embedders' => 'embedders',
    ]],
    'indexation' => [IndexationController::class, [
        'GET /indexation' => 'show',
        'GET /indexation/backlog' => 'backlog',
        'POST /indexation' => 'start',
        'GET /activity' => 'activity',
        'POST /activity/(?P<id>[a-f0-9]{12})/retry' => 'retry',
        'POST /legacy-indexes/delete' => 'deleteLegacyIndexes',
    ]],
    'overview' => [OverviewController::class, ['GET /overview' => 'show']],
    'search preview' => [SearchPreviewController::class, ['POST /search' => 'search', 'POST /wp-query' => 'wpQuery']],
    'settings' => [SettingsController::class, [
        'GET /settings' => 'show',
        'POST /settings' => 'update',
        'POST /settings/test' => 'test',
        'POST /settings/listings-key' => 'rotateListingsKey',
    ]],
    'setup' => [SetupController::class, ['GET /setup' => 'show', 'POST /setup' => 'update']],
    'listings' => [ListingsController::class, [
        'GET /listings' => 'index',
        'GET /listings/(?P<id>[a-z0-9][a-z0-9_-]*)/parity' => 'parity',
    ]],
    'SEO rules' => [SeoRulesController::class, [
        'GET /listings/seo-rules' => 'index',
        'POST /listings/seo-rules' => 'save',
        'DELETE /listings/seo-rules/(?P<id>\d+)' => 'delete',
        'POST /listings/seo-rules/(?P<id>\d+)/duplicate' => 'duplicate',
        'GET /listings/seo-rules/export' => 'export',
        'POST /listings/seo-rules/import' => 'import',
        'GET /listings/seo-rules/preview' => 'preview',
    ]],
    'suggest' => [SuggestController::class, [
        'GET /suggest' => 'index',
        'POST /suggest/key' => 'rotateKey',
        'POST /suggest/host' => 'saveHost',
    ]],
]);

it('registers its routes, each answered by its method', function (string $class, array $expected) {
    $controller = new $class;
    $controller->registerRoutes();
    $routes = registeredRoutes();

    expect(array_keys($routes))->toEqualCanonicalizing(array_keys($expected));
    foreach ($expected as $route => $method) {
        expect($routes[$route]['callback'])->toBe([$controller, $method]);
    }
})->with('admin controllers');

it('opens every route to those who manage the options only', function (string $class) {
    (new $class)->registerRoutes();

    foreach (registeredRoutes() as $route) {
        $GLOBALS['capabilities'] = ['edit_posts', 'edit_others_posts', 'publish_pages', 'read'];
        expect(($route['permission'])())->toBeFalse();

        $GLOBALS['capabilities'] = ['manage_options'];
        expect(($route['permission'])())->toBeTrue();
    }
})->with('admin controllers');

it('declares what a request may send', function (string $class, string $route, array $args) {
    (new $class)->registerRoutes();

    expect(registeredRoutes()[$route]['args'])->toBe($args);
})->with([
    'the setup state' => [SetupController::class, 'POST /setup', ['state' => ['type' => ['string', 'null'], 'enum' => ['completed', 'dismissed', 'reset', null]]]],
    'the indexation mode' => [IndexationController::class, 'POST /indexation', ['mode' => ['type' => 'string', 'enum' => ['update', 'rebuild'], 'default' => 'update']]],
    'the language of a parity' => [ListingsController::class, 'GET /listings/(?P<id>[a-z0-9][a-z0-9_-]*)/parity', ['lang' => ['type' => 'string', 'default' => '']]],
    'the previewed URL' => [SeoRulesController::class, 'GET /listings/seo-rules/preview', ['url' => ['type' => 'string', 'required' => true]]],
    'the public host' => [SuggestController::class, 'POST /suggest/host', ['public_host' => ['type' => 'string', 'required' => true]]],
]);

it('opens the visitors endpoints to everyone, reading only', function (string $class, array $expected) {
    $class::routes();
    $routes = registeredRoutes();

    expect(array_keys($routes))->toBe(array_keys($expected));
    foreach ($expected as $route => [$method, $args]) {
        expect($routes[$route])->toBe(['callback' => [$class, $method], 'permission' => '__return_true', 'args' => $args]);
    }
})->with([
    'listings' => [ListingsRest::class, [
        'GET /listings/(?P<id>[a-z0-9][a-z0-9_-]*)/token' => ['token', []],
        'GET /listings/(?P<id>[a-z0-9][a-z0-9_-]*)/fragment' => ['fragment', ['url' => ['type' => 'string', 'required' => true]]],
    ]],
    'suggest' => [SuggestRest::class, [
        'GET /suggest/(?P<id>[a-z0-9][a-z0-9_-]*)/token' => ['token', []],
        'GET /suggest/(?P<id>[a-z0-9][a-z0-9_-]*)/search' => ['search', ['q' => ['type' => 'string', 'required' => true]]],
    ]],
]);
