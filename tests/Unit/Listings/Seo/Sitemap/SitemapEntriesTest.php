<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Seo\Sitemap;

use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Seo\Sitemap\SitemapEntries;

use const Pollora\MeiliScout\Tests\SeoArea\BASE;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\meilisearch;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\rulesTable;
use function Pollora\MeiliScout\Tests\SeoArea\searchAnswer;
use function Pollora\MeiliScout\Tests\SeoArea\term;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once dirname(__DIR__).'/support.php';

const CATEGORY = 'taxonomies.category.tree';

const TAG = 'taxonomies.post_tag.term_id';

function sitemapListing(string $id = 'projects', array $args = [])
{
    return listing($id, $args + ['route' => ['page' => 5], 'facets' => [
        'category' => ['source' => 'taxonomy:category', 'path' => 'in'],
        'tag' => ['source' => 'taxonomy:post_tag', 'path' => 'about'],
        'color' => ['source' => 'meta:color'],
    ]]);
}

/**
 * Meilisearch counting these terms, and that many posts for a search without facets.
 */
function counting(array $distribution, int $total = 0): \ArrayObject
{
    return meilisearch(fn (string $method, string $path, ?array $body) => ['results' => array_map(
        fn (array $query): array => ['indexUid' => $query['indexUid']] + searchAnswer(array_intersect_key($distribution, array_flip($query['facets'] ?? [])), $total),
        $body['queries']
    )]);
}

function locations(): array
{
    return array_column(SitemapEntries::build(), 'loc');
}

beforeEach(function () {
    isolate();
    $GLOBALS['wp_options']['blog_public'] = '1';
    wpStub('get_permalink', BASE);
    wpStub('get_locale', 'fr_FR');
    $GLOBALS['terms'] = [
        3 => term(3, 'news', 'News'),
        4 => term(4, 'press', 'Press'),
        12 => term(12, 'php', 'PHP', 'post_tag'),
    ];
    $this->table = rulesTable();
});
afterEach(fn () => restore());

it('lists each term of the path with enough results, searched once among the published posts', function () {
    sitemapListing();
    $requests = counting([CATEGORY => ['3' => 3, '4' => 2, '999' => 50], TAG => ['12' => 7]]);

    expect(SitemapEntries::build())->toBe([
        ['loc' => BASE.'in-news/', 'listing' => 'projects', 'language' => ''],
        ['loc' => BASE.'about-php/', 'listing' => 'projects', 'language' => ''],
    ]);

    $query = $requests[0]['body']['queries'][0];

    expect($requests)->toHaveCount(1)
        ->and($query['facets'])->toBe([CATEGORY, TAG])
        ->and($query['limit'])->toBe(0)
        ->and($query['indexUid'])->toBe('example_test_posts')
        ->and($query['filter'][0])->toStartWith('(')->toContain('publish');
});

it('lists the view of two terms a rule names, when it has enough results', function (int $total, array $expected) {
    sitemapListing();
    $this->table->add(1, 'projects', '', 'category=3|tag=12', []);
    $requests = counting([], $total);

    expect(locations())->toBe($expected)
        ->and($requests[1]['body']['queries'][0]['filter'][0])->toContain("'news'", "'php'");
})->with([
    'enough' => [3, [BASE.'in-news/about-php/']],
    'too few' => [2, []],
]);

it('lists each term met with the one a rule fixes, any value of the other', function () {
    sitemapListing();
    $this->table->add(1, 'projects', 'fr_FR', 'category=*|tag=12', []);
    $requests = counting([CATEGORY => ['3' => 5, '4' => 1]]);

    expect(locations())->toBe([BASE.'in-news/', BASE.'in-news/about-php/'])
        ->and($requests[1]['body']['queries'][0]['facets'])->toBe([CATEGORY])
        ->and($requests[1]['body']['queries'][0]['filter'][0])->toContain("'php'")->not->toContain("'news'");
});

it('takes nothing from a rule that names no view', function (string $locale, string $key) {
    sitemapListing();
    $this->table->add(1, 'projects', $locale, $key, []);
    $requests = counting([], 50);

    expect(locations())->toBe([])
        ->and($requests)->toHaveCount(1);
})->with([
    'another language' => ['en_GB', 'category=3|tag=12'],
    'one facet' => ['', 'category=3'],
    'any of both' => ['', 'category=*|tag=*'],
    'a facet outside the path' => ['', 'category=3|color=7'],
    'a term that is gone' => ['', 'category=999|tag=12'],
    'a malformed key' => ['', 'category|tag=12'],
]);

it('looks for no view of two facets at a depth of one', function () {
    sitemapListing(args: ['seo' => ['max_depth' => 1]]);
    $this->table->add(1, 'projects', '', 'category=3|tag=12', []);
    $requests = counting([], 50);

    expect(locations())->toBe([])
        ->and($requests)->toHaveCount(1);
});

it('lists a view named twice once', function () {
    sitemapListing();
    $this->table->add(1, 'projects', '', 'category=3|tag=12', []);
    $this->table->add(2, 'projects', 'fr_FR', 'category=3|tag=12', []);
    counting([], 5);

    expect(locations())->toBe([BASE.'in-news/about-php/']);
});

it('lists each language\'s views, with its rules', function () {
    sitemapListing();
    $this->table->add(1, 'projects', 'en_GB', 'category=3|tag=12', []);
    counting([], 5);
    $languages = new TwoLanguages;
    Languages::use($languages);

    expect(SitemapEntries::build())->toBe([['loc' => BASE.'in-news/about-php/', 'listing' => 'projects', 'language' => 'en']])
        ->and($languages->now)->toBe('fr');
});

it('skips the listings that have no views to list', function (array $args) {
    DefinitionRegistry::declare('broken', ['post_types' => []]);
    sitemapListing(args: $args);
    $requests = counting([CATEGORY => ['3' => 9]]);

    expect(locations())->toBe([])
        ->and($requests)->toHaveCount(0);
})->with([
    'no route' => [['route' => [], 'facets' => []]],
    'no SEO' => [['seo' => false]],
    'a depth of zero' => [['seo' => ['max_depth' => 0]]],
    'no facet in the path' => [['facets' => ['color' => ['source' => 'meta:color']]]],
]);

it('lists nothing on a site closed to search engines', function () {
    sitemapListing();
    $requests = counting([CATEGORY => ['3' => 9]]);
    $GLOBALS['wp_options']['blog_public'] = '0';

    expect(locations())->toBe([])
        ->and($requests)->toHaveCount(0);
});

it('lists nothing for a listing without a first page, or without Meilisearch', function () {
    sitemapListing();
    expect(locations())->toBe([]);

    counting([CATEGORY => ['3' => 9]]);
    wpStub('get_permalink', '');
    expect(locations())->toBe([]);
});

it('leaves out a listing Meilisearch refuses, and logs it', function () {
    sitemapListing();
    meilisearch(fn () => 500);
    $log = tempnam(sys_get_temp_dir(), 'log');
    $before = ini_set('error_log', $log);

    try {
        expect(locations())->toBe([]);
        expect((string) file_get_contents($log))->toContain('could not list the views of the listing projects', 'refused by the test');
    } finally {
        ini_set('error_log', (string) $before);
        unlink($log);
    }
});

it('builds nothing before init, when no listing is declared yet', function () {
    wpStub('did_action', 0);

    expect(SitemapEntries::all())->toBe([])
        ->and(wpCalls('get_transient'))->toBe([])
        ->and(wpCalls('set_transient'))->toBe([]);
});

it('keeps the views for an hour', function () {
    sitemapListing();
    counting([CATEGORY => ['3' => 9]]);
    wpStub('did_action', 1);

    $entries = SitemapEntries::all();

    expect(array_column($entries, 'loc'))->toBe([BASE.'in-news/'])
        ->and($GLOBALS['transients']['meiliscout_listings_sitemap'])->toBe($entries)
        ->and(array_values(array_filter(wpCalls('set_transient'), fn (array $call): bool => $call[0] === 'meiliscout_listings_sitemap'))[0][2])->toBe(3600);
});

it('serves the views it kept, through the filter', function () {
    wpStub('did_action', 1);
    $GLOBALS['transients']['meiliscout_listings_sitemap'] = [['loc' => 'https://example.test/kept/', 'listing' => 'x', 'language' => '']];
    $requests = counting([]);

    expect(array_column(SitemapEntries::all(), 'loc'))->toBe(['https://example.test/kept/'])
        ->and($requests)->toHaveCount(0);

    $GLOBALS['filters']['meiliscout/listings/sitemap_entries'] = [3 => ['loc' => 'https://example.test/mine/']];

    expect(SitemapEntries::all())->toBe([['loc' => 'https://example.test/mine/']]);
});
