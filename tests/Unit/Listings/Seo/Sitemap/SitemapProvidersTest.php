<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Seo\Sitemap;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Seo\Sitemap\CoreProvider;
use Pollora\MeiliScout\Listings\Seo\Sitemap\RankMathProvider;
use Pollora\MeiliScout\Listings\Seo\Sitemap\Sitemaps;
use Pollora\MeiliScout\Listings\Seo\Sitemap\YoastProvider;

use function Pollora\MeiliScout\Tests\SeoArea\declareSitemapPlugins;
use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\polylangServes;
use function Pollora\MeiliScout\Tests\SeoArea\printed;
use function Pollora\MeiliScout\Tests\SeoArea\restore;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once dirname(__DIR__).'/support.php';
require_once __DIR__.'/sitemapPlugins.php';

/**
 * Five views kept by the sitemap, a1 to a5, the even ones English.
 */
function fiveViews(): void
{
    wpStub('did_action', 1);
    $GLOBALS['transients']['meiliscout_listings_sitemap'] = array_map(
        fn (int $n): array => ['loc' => "https://example.test/a{$n}/", 'listing' => 'projects', 'language' => $n % 2 === 0 ? 'en' : 'fr'],
        range(1, 5)
    );
}

beforeEach(function () {
    isolate();
    declareSitemapPlugins();
    $this->server = $_SERVER;
});
afterEach(function () {
    $_SERVER = $this->server;
    unset($GLOBALS['seo_area_pll']);
    restore();
});

it('offers the views to every sitemap', function () {
    Sitemaps::boot();

    expect(array_column(wpCalls('add_filter'), 0))->toBe(['wpseo_sitemaps_providers', 'rank_math/sitemap/providers', 'seopress_sitemaps_external_link', 'aioseo_sitemap_indexes'])
        ->and($GLOBALS['actions']['init'])->toBe([['callback' => [Sitemaps::class, 'registerCore'], 'priority' => 10]])
        ->and($GLOBALS['actions']['parse_request'])->toBe([['callback' => [Sitemaps::class, 'serve'], 'priority' => 0]]);
});

it('registers a provider in WordPress\'s sitemaps, under a name of letters', function () {
    Sitemaps::registerCore();

    [$name, $provider] = wpCalls('wp_register_sitemap_provider')[0];

    expect($name)->toBe('listings')
        ->and($provider)->toBeInstanceOf(CoreProvider::class)
        ->and((new \ReflectionProperty($provider, 'name'))->getValue($provider))->toBe('listings')
        ->and((new \ReflectionProperty($provider, 'object_type'))->getValue($provider))->toBe('meiliscout-listing');
});

it('adds its provider after Yoast\'s and Rank Math\'s', function () {
    $theirs = new \stdClass;

    expect(Sitemaps::yoast([$theirs]))->toHaveCount(2)->sequence(fn ($p) => $p->toBe($theirs), fn ($p) => $p->toBeInstanceOf(YoastProvider::class))
        ->and(Sitemaps::rankMath([$theirs]))->toHaveCount(2)->sequence(fn ($p) => $p->toBe($theirs), fn ($p) => $p->toBeInstanceOf(RankMathProvider::class));
});

it('names its own sitemap in SEOPress\'s and All in One SEO\'s index', function () {
    fiveViews();

    expect(Sitemaps::seoPress(null))->toBe([['sitemap_url' => 'https://example.test/meiliscout-listings-sitemap.xml']])
        ->and(Sitemaps::seoPress(['x' => ['sitemap_url' => 'u']]))->toHaveCount(2);

    $indexes = Sitemaps::aioseo([]);

    expect($indexes)->toHaveCount(1)
        ->and($indexes[0]['loc'])->toBe('https://example.test/meiliscout-listings-sitemap.xml')
        ->and($indexes[0]['count'])->toBe(5)
        ->and($indexes[0]['lastmod'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/');
});

it('names no sitemap without views', function () {
    wpStub('did_action', 0);

    expect(Sitemaps::seoPress([]))->toBe([])
        ->and(Sitemaps::aioseo([]))->toBe([]);
});

it('writes the views as an XML sitemap, their addresses escaped', function () {
    expect(Sitemaps::xml([['loc' => 'https://example.test/a/?x=1&y=<2>', 'listing' => 'p', 'language' => '']]))->toBe(
        '<?xml version="1.0" encoding="UTF-8"?>'."\n".
        '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n".
        "\t<url><loc>https://example.test/a/?x=1&amp;y=&lt;2&gt;</loc></url>\n".
        '</urlset>'."\n"
    );
});

it('leaves every other request to WordPress', function (string $uri) {
    $_SERVER['REQUEST_URI'] = $uri;

    expect(printed(fn () => Sitemaps::serve(new \WP)))->toBe('')
        ->and(wpCalls('status_header'))->toBe([]);
})->with(['/', '/sitemap.xml', '/blog/meiliscout-listings-sitemap.xml', '/meiliscout-listings-sitemap.xml/x']);

function provider(string $plugin): YoastProvider|RankMathProvider
{
    return $plugin === 'Yoast' ? new YoastProvider : new RankMathProvider;
}

it('handles its own type only', function (string $plugin) {
    $class = provider($plugin)::class;

    expect((new $class)->handles_type('meiliscout-listing'))->toBeTrue()
        ->and((new $class)->handles_type('post'))->toBeFalse();
})->with(['Yoast', 'Rank Math']);

it('indexes one sitemap per page of views', function (string $plugin, string $root) {
    $class = provider($plugin)::class;
    fiveViews();

    expect(array_column((new $class)->get_index_links(2), 'loc'))->toBe([
        $root.'meiliscout-listing-sitemap.xml',
        $root.'meiliscout-listing-sitemap2.xml',
        $root.'meiliscout-listing-sitemap3.xml',
    ])
        ->and((new $class)->get_index_links(5))->toHaveCount(1)
        ->and((new $class)->get_index_links(0))->toHaveCount(5);
})->with([
    ['Yoast', 'https://example.test/'],
    ['Rank Math', 'https://example.test/rm/'],
]);

it('lists a page of views', function (string $plugin) {
    fiveViews();
    $provider = provider($plugin);

    expect($provider->get_sitemap_links('meiliscout-listing', 2, 2))->toBe([['loc' => 'https://example.test/a3/'], ['loc' => 'https://example.test/a4/']])
        ->and($provider->get_sitemap_links('meiliscout-listing', 2, 3))->toBe([['loc' => 'https://example.test/a5/']])
        ->and($provider->get_sitemap_links('meiliscout-listing', 2, 0)[0])->toBe(['loc' => 'https://example.test/a1/']);
})->with(['Yoast', 'Rank Math']);

it('pages WordPress\'s sitemap of the views', function () {
    fiveViews();
    wpStub('wp_sitemaps_get_max_urls', 2);
    $provider = new CoreProvider;

    expect($provider->get_max_num_pages())->toBe(3)
        ->and($provider->get_url_list(2))->toBe([['loc' => 'https://example.test/a3/'], ['loc' => 'https://example.test/a4/']])
        ->and(wpCalls('wp_sitemaps_get_max_urls')[0])->toBe(['meiliscout-listing']);
});

it('lists the views of the language Polylang serves the sitemap in', function () {
    fiveViews();
    wpStub('wp_sitemaps_get_max_urls', 10);
    polylangServes('en');

    expect((new CoreProvider)->get_url_list(1))->toBe([['loc' => 'https://example.test/a2/'], ['loc' => 'https://example.test/a4/']]);

    polylangServes('');

    expect((new CoreProvider)->get_url_list(1))->toHaveCount(5);
});

it('lists every language\'s views with another multilingual plugin', function () {
    fiveViews();
    wpStub('wp_sitemaps_get_max_urls', 10);
    Languages::use(new TwoLanguages);

    expect((new CoreProvider)->get_url_list(1))->toHaveCount(5);
});
