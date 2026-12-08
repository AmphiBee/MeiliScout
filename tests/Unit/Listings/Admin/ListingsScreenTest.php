<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Admin;

use Pollora\MeiliScout\Listings\Admin\ListingsController;
use Pollora\MeiliScout\Listings\Admin\ListingsSettings;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Language\LanguageAdapter;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\keyRoutes;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;

require_once dirname(__DIR__).'/wordpress.php';
require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    DefinitionRegistry::reset();
    Languages::use(null);
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_version'] = '6.9';
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test';
});

afterEach(function () {
    DefinitionRegistry::reset();
    Languages::use(null);
    forgetClients();
    $GLOBALS['listings_wordpress'] = false;
    unset($GLOBALS['wp_version']);
    leaveSite();
});

it('lists the languages with their locale, the SEO plugin and the sitemap', function () {
    $adapter = test()->createStub(LanguageAdapter::class);
    $adapter->method('languages')->willReturn(['fr', 'en']);
    $adapter->method('locale')->willReturnMap([['fr', 'fr_FR'], ['en', 'en_GB']]);
    Languages::use($adapter);
    wpStub('did_action', 0);

    $data = (new ListingsController)->index()->get_data();

    expect($data['listings'])->toBe([])
        ->and($data['languages'])->toBe([['code' => 'fr', 'locale' => 'fr_FR'], ['code' => 'en', 'locale' => 'en_GB']])
        ->and($data['seo_adapter'])->toBeString()
        ->and($data['sitemap'])->toBe(['url' => 'https://example.test/meiliscout-listings-sitemap.xml', 'views' => 0]);
});

it('answers 404 to the counts of a listing that is not declared or cannot be served', function (string $id) {
    DefinitionRegistry::declare('broken', ['post_types' => ['unindexed']]);

    $response = (new ListingsController)->parity(new \WP_REST_Request(['id' => $id, 'lang' => '']));

    expect($response->get_error_code())->toBe('meiliscout_listing')
        ->and($response->get_error_data())->toBe(['status' => 404]);
})->with(['unknown', 'broken']);

it('refuses a language the site does not have', function () {
    DefinitionRegistry::declare('news', ['post_types' => ['post']]);

    $response = (new ListingsController)->parity(new \WP_REST_Request(['id' => 'news', 'lang' => 'xx']));

    expect($response->get_error_message())->toBe('Unknown language.')
        ->and($response->get_error_data())->toBe(['status' => 400]);
});

it('compares the counts of a listing with MySQL', function () {
    DefinitionRegistry::declare('news', ['post_types' => ['post'], 'transport' => 'client', 'client_card' => '<h2></h2>']);
    $GLOBALS['wp_locale'] = (object) ['month' => [], 'month_abbrev' => [], 'weekday' => [], 'weekday_abbrev' => [], 'meridiem' => []];
    (new FakeMeili(['POST /multi-search' => ['results' => [['hits' => [], 'estimatedTotalHits' => 4], ['hits' => []]]]]))->install();

    $data = (new ListingsController)->parity(new \WP_REST_Request(['id' => 'news', 'lang' => '']))->get_data();
    unset($GLOBALS['wp_locale']);

    expect($data['language'])->toBe('')
        ->and($data['total'])->toBe(['shown' => 4, 'mysql' => 0])
        ->and($data['diffs'])->toBeGreaterThan(0);
});

it('shows what the admin should know of the module', function () {
    DefinitionRegistry::declare('news', ['post_types' => ['post']]);
    DefinitionRegistry::declare('broken', ['post_types' => ['unindexed']]);
    $GLOBALS['wp_options'] += [
        'meiliscout/listings_enabled' => true,
        'meiliscout/listings_public_host' => 'https://search.example.test',
        'meiliscout/listings_styles' => false,
        'meiliscout/listings_colors' => ['accent' => '#000', 'text' => 4],
        'meiliscout/listings_key' => ['uid' => 'u', 'key' => 'secret', 'index' => 'example_test_posts'],
    ];

    $payload = ListingsSettings::payload();

    expect($payload)->toMatchArray([
        'enabled' => true,
        'unavailable' => null,
        'public_host' => 'https://search.example.test',
        'host' => 'http://meili.example.test',
        'effective_host' => 'https://search.example.test',
        'key' => ['uid' => 'u', 'current' => true],
        'styles' => false,
        'hydration_ignored' => false,
    ])
        ->and($payload['listings'])->toBe([
            ['id' => 'news', 'errors' => []],
            ['id' => 'broken', 'errors' => ['The post type "unindexed" is not indexed (Content › Post types).']],
        ])
        ->and((array) $payload['colors'])->toBe(['accent' => '#000'])
        ->and(json_encode($payload))->not->toContain('secret');
});

it('says a key of another index is no longer current, and that there is none before one is made', function () {
    expect(ListingsSettings::payload()['key'])->toBeNull();

    $GLOBALS['wp_options']['meiliscout/listings_key'] = ['uid' => 'u', 'key' => 'k', 'index' => 'old_posts'];

    expect(ListingsSettings::payload()['key'])->toBe(['uid' => 'u', 'current' => false]);
});

it('says which WordPress the module needs, not that it is merely off', function (string $version, bool $enabled, ?string $message) {
    $GLOBALS['wp_version'] = $version;
    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = $enabled;

    expect(ListingsSettings::payload()['unavailable'])->toBe($message);
})->with([
    'too old' => ['6.8', true, 'Listings need WordPress 6.9 or later.'],
    'off' => ['6.8', false, null],
    'recent' => ['6.9', true, null],
]);

it('saves the switches only when they are booleans', function () {
    ListingsSettings::save(['enabled' => 'yes', 'styles' => 1]);
    expect($GLOBALS['wp_options'])->not->toHaveKeys(['meiliscout/listings_enabled', 'meiliscout/listings_styles']);

    ListingsSettings::save(['enabled' => true, 'styles' => false]);
    expect($GLOBALS['wp_options']['meiliscout/listings_enabled'])->toBeTrue()
        ->and($GLOBALS['wp_options']['meiliscout/listings_styles'])->toBeFalse();
});

it('keeps the colors that are hex colors or palette presets', function () {
    ListingsSettings::save(['colors' => ['accent' => 'preset:Pri mary!', 'text' => '#abc', 'background' => 'red;}', 'other' => '#000']]);

    expect($GLOBALS['wp_options']['meiliscout/listings_colors'])->toBe(['accent' => 'preset:primary', 'text' => '#abc']);
});

it('makes a new key, or says it could not', function () {
    (new FakeMeili(keyRoutes()))->install();
    expect(ListingsSettings::rotate())->toBeTrue();

    forgetClients();
    unset($GLOBALS['wp_options']['meiliscout/meili_host']);
    expect(ListingsSettings::rotate())->toBeFalse();
});
