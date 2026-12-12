<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Foundation;

use Meilisearch\Client;
use Pollora\MeiliScout\Foundation\Application;
use Pollora\MeiliScout\Foundation\Container;
use Pollora\MeiliScout\Foundation\ServiceNotFoundException;
use Pollora\MeiliScout\Geo\UnservedGeoQuery;
use Pollora\MeiliScout\Providers\QueryServiceProvider;
use Pollora\MeiliScout\Query\MeiliQueryBuilder;
use Pollora\MeiliScout\Query\QueryIntegration;
use Pollora\MeiliScout\Query\Terms\TermSqlFilters;

use function Pollora\MeiliScout\Tests\Unit\Services\freshIndexingState;
use function Pollora\MeiliScout\Tests\Unit\Services\restoreIndexingState;

require_once dirname(__DIR__).'/Services/indexingDoubles.php';

/** The notices the container's admin_notices callback prints. */
function connectionNotices(): string
{
    new Container;
    ob_start();
    $GLOBALS['actions']['admin_notices'][0]['callback']();

    return (string) ob_get_clean();
}

/** What the factory's probe of a key concluded. */
function probed(string $key, string $verdict): void
{
    $GLOBALS['transients']['meiliscout_probe_'.md5('https://meili.example.test|'.$key)] = $verdict;
}

beforeEach(function () {
    freshIndexingState();
    $this->capabilities = $GLOBALS['capabilities'] ?? null;
    $GLOBALS['capabilities'] = ['manage_options'];
    $this->get = $_GET;
    $_GET = [];
    $this->watching = (new \ReflectionProperty(TermSqlFilters::class, 'watching'))->getValue();
    wpStub('admin_url', fn (string $path = '') => "https://example.test/wp-admin/{$path}");
});

afterEach(function () {
    (new \ReflectionProperty(TermSqlFilters::class, 'watching'))->setValue(null, $this->watching);
    $_GET = $this->get;
    $GLOBALS['capabilities'] = $this->capabilities;
    restoreIndexingState();
});

it('holds the query services, and no client while Meilisearch is not configured', function () {
    $container = new Container;

    expect($container->get(MeiliQueryBuilder::class))->toBeInstanceOf(MeiliQueryBuilder::class)
        ->and($container->get(QueryIntegration::class))->toBe($container->get(QueryIntegration::class))
        ->and($container->has(Client::class))->toBeTrue()
        ->and($container->has('unknown'))->toBeFalse();
});

it('says which service it does not have', function () {
    expect(fn () => (new Container)->get('unknown'))->toThrow(ServiceNotFoundException::class, 'Service not found: unknown');
});

it('knows the services bound to it', function (string $method) {
    $container = new Container;

    $container->{$method}(\ArrayObject::class);

    expect($container->has(\ArrayObject::class))->toBeTrue();
})->with(['bind', 'singleton']);

it('gives its application one container', function () {
    $application = new Application;

    expect($application->getContainer())->toBe($application->getContainer())
        ->and($application->getContainer()->has(QueryIntegration::class))->toBeTrue();
});

it('tells an administrator Meilisearch is not configured, with a link to the settings', function () {
    expect(connectionNotices())->toContain('notice-error')
        ->toContain('not configured yet')
        ->toContain('href="https://example.test/wp-admin/admin.php?page=meiliscout#/settings"');
});

it('tells which key Meilisearch does not accept', function (string $admin, ?string $search, array $messages) {
    update_option('meiliscout/meili_host', 'https://meili.example.test');
    update_option('meiliscout/meili_key', 'admin-key');
    probed('admin-key', $admin);
    if ($search !== null) {
        update_option('meiliscout/meili_search_key', 'search-key');
        probed('search-key', $search);
    }

    $html = connectionNotices();

    expect(substr_count($html, 'notice-error'))->toBe(count($messages));
    foreach ($messages as $message) {
        expect($html)->toContain($message);
    }
})->with([
    'all answers' => ['available', 'available', []],
    'no search key' => ['available', null, []],
    'admin key' => ['unavailable', null, ['host and API key are correct']],
    'search key' => ['available', 'unavailable', ['host and API search key are correct']],
]);

it('shows no notice to other users, nor on the plugin\'s own page', function (array $capabilities, array $get) {
    $GLOBALS['capabilities'] = $capabilities;
    $_GET = $get;

    expect(connectionNotices())->toBe('');
})->with([
    'not an administrator' => [['edit_posts'], []],
    'the MeiliScout page' => [['manage_options'], ['page' => 'meiliscout']],
]);

it('plugs the queries in, with or without a container', function (bool $withContainer) {
    $container = $withContainer ? new Container : null;
    $GLOBALS['wp_calls'] = [];

    (new QueryServiceProvider($container))->register();

    $filters = array_column(wpCalls('add_filter'), 0);
    $postsAnsweredBy = array_map(
        static fn (array $call): string => is_array($call[1]) && is_object($call[1][0]) ? $call[1][0]::class : '',
        array_values(array_filter(wpCalls('add_filter'), static fn (array $call): bool => $call[0] === 'posts_pre_query'))
    );

    expect($filters)->toContain('terms_pre_query', 'qm/collectors', 'qm/outputter/html')
        ->and(in_array(QueryIntegration::class, $postsAnsweredBy, true))->toBe(! $withContainer)
        ->and($postsAnsweredBy)->toContain(UnservedGeoQuery::class)
        ->and(function_exists('meiliscout_register_geo'))->toBeTrue()
        ->and(array_keys($GLOBALS['actions']))->toContain('rest_api_init', 'wp', 'plugins_loaded');
})->with([
    'with a container, which holds the integration already' => [true],
    'without' => [false],
]);

it('answers the REST searches of the indexed types and taxonomies only', function () {
    update_option('meiliscout/indexed_post_types', ['post', 'book']);
    update_option('meiliscout/indexed_taxonomies', ['genre']);
    (new QueryServiceProvider)->register();
    $GLOBALS['wp_calls'] = [];

    $GLOBALS['actions']['rest_api_init'][0]['callback']();

    expect(array_column(wpCalls('add_filter'), 0))->toBe(['rest_post_query', 'rest_book_query', 'rest_genre_query']);
});
