<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Seo;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Listings;
use Pollora\MeiliScout\Listings\Seo\SeoPolicy;
use Pollora\MeiliScout\Listings\Seo\SeoRule;
use Pollora\MeiliScout\Listings\Seo\SeoView;
use Pollora\MeiliScout\Listings\Seo\StructuredData;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\result;
use function Pollora\MeiliScout\Tests\SeoArea\rulesTable;
use function Pollora\MeiliScout\Tests\SeoArea\term;
use function Pollora\MeiliScout\Tests\SeoArea\view;

use const Pollora\MeiliScout\Tests\SeoArea\BASE;

require_once __DIR__.'/support.php';

/**
 * Page 5 of the listing's route, served with that result (Listings::result() runs it once per page).
 */
function onRoute($result): void
{
    wpStub('is_singular', true);
    wpStub('get_queried_object_id', 5);
    (new \ReflectionProperty(Listings::class, 'results'))->setValue(null, [$result->definition->id => [$result, BASE]]);
}

function pathListing(array $args = [])
{
    return listing('projects', $args + ['route' => ['page' => 5], 'per_page' => 6, 'facets' => [
        'category' => ['source' => 'taxonomy:category', 'path' => 'in'],
        'tag' => ['source' => 'taxonomy:post_tag', 'path' => 'about'],
        'color' => ['source' => 'meta:color'],
    ]]);
}

beforeEach(function () {
    isolate();
    wpStub('get_bloginfo', 'Example');
    wpStub('get_the_title', 'Our &amp; projects');
    wpStub('get_permalink', fn (mixed $post): string => 'https://example.test/?p='.(is_object($post) ? $post->ID : $post));
    wpStub('get_locale', 'fr_FR');
    wpStub('get_post_ancestors', []);
    $GLOBALS['wp_options']['blog_public'] = '1';
});
afterEach(fn () => restore());

it('reads the view before the SEO plugins, on wp', function () {
    SeoPolicy::boot();

    expect($GLOBALS['actions']['wp'])->toBe([['callback' => [SeoPolicy::class, 'resolve'], 'priority' => 0]]);
});

it('makes the view of the listing on the route the request\'s, and hooks the SEO adapter once', function () {
    $result = result(pathListing(), total: 20);
    onRoute($result);

    SeoPolicy::resolve();
    SeoPolicy::resolve();

    expect(SeoPolicy::current()?->canonical)->toBe(BASE)
        ->and(SeoPolicy::current()?->total)->toBe(20)
        ->and(SeoPolicy::currentResult())->toBe($result)
        ->and(array_column(wpCalls('add_filter'), 0))->toBe(['wp_robots', 'get_canonical_url', 'pre_get_document_title']);
});

it('has no view on the admin, a feed or a 404, nor keeps the one before', function (string $conditional) {
    onRoute(result(pathListing(), total: 20));
    SeoPolicy::resolve();
    wpStub($conditional, true);

    SeoPolicy::resolve();

    expect(SeoPolicy::current())->toBeNull()
        ->and(SeoPolicy::currentResult())->toBeNull();
})->with(['is_admin', 'is_feed', 'is_404']);

it('has no view for a listing without SEO', function () {
    onRoute(result(pathListing(['seo' => false]), total: 20));

    SeoPolicy::resolve();

    expect(SeoPolicy::current())->toBeNull()
        ->and(wpCalls('add_filter'))->toBe([]);
});

it('answers 404 past the last page', function () {
    onRoute(result(pathListing(), new ListingState(page: 5), 20));
    $GLOBALS['wp_query'] = new class
    {
        public bool $notFound = false;

        public function set_404(): void
        {
            $this->notFound = true;
        }
    };

    SeoPolicy::resolve();

    expect($GLOBALS['wp_query']->notFound)->toBeTrue()
        ->and(wpCalls('status_header'))->toBe([[404]])
        ->and(SeoPolicy::current())->toBeNull();
});

it('keeps page 1 of an empty listing, with its view', function () {
    onRoute(result(pathListing(), total: 0));

    SeoPolicy::resolve();

    expect(SeoPolicy::current()?->reason)->toBe('empty')
        ->and(wpCalls('status_header'))->toBe([]);
});

it('computes the view of a result once, and gives the request\'s for the request\'s result', function () {
    $mine = result(pathListing(), total: 20);
    onRoute($mine);
    SeoPolicy::resolve();
    $other = result($mine->definition, total: 7);

    $first = SeoPolicy::viewOf($other, BASE);

    expect(SeoPolicy::viewOf($mine, BASE))->toBe(SeoPolicy::current())
        ->and(SeoPolicy::viewOf($other, BASE))->toBe($first)
        ->and($first->total)->toBe(7);
});

it('names a view with the rule of its terms, in the request\'s language', function () {
    $table = rulesTable();
    $GLOBALS['wpdb'] = $db = new class extends \Pollora\MeiliScout\Tests\SeoArea\RulesTable
    {
        public function get_row(string $sql, string $output): ?array
        {
            $this->sql[] = $sql;

            return $this->rows[1];
        }
    };
    $db->add(1, 'projects', 'fr_FR', 'category=3', ['title' => '{category} {sep} {title} {sep} {site}', 'h1' => '{category}: {total}'], 2);
    $GLOBALS['tax_terms'] = [term(3, 'news', 'News')];
    $GLOBALS['filters']['document_title_separator'] = '|';

    $view = SeoPolicy::forResult(result(pathListing(), new ListingState(['category' => ['news']]), 9), BASE);

    // {sep} is the separator of page titles, not a variable of rules
    expect($view->title)->toBe('News {sep} Our & projects {sep} Example')
        ->and($view->h1)->toBe('News: 9')
        ->and($view->rule?->id)->toBe(1)
        ->and($view->crumbs)->toBe([['name' => 'News', 'url' => BASE.'in-news/']])
        ->and($db->sql[0])->toContain("listing = 'projects'", "locale IN ('fr_FR', '')", "rule_key IN ('category=3','category=*')");
});

it('looks for no rule on a view rules cannot describe', function () {
    $table = rulesTable();

    $view = SeoPolicy::forResult(result(pathListing(), new ListingState(search: 'x'), 9), BASE);

    expect($view->rule)->toBeNull()
        ->and($table->sql)->toBe([]);
});

it('tells a site closed to search engines apart', function (string $option, bool $public) {
    $GLOBALS['wp_options']['blog_public'] = $option;

    expect(SeoPolicy::forResult(result(pathListing(), total: 9), BASE)->blogPublic)->toBe($public);
})->with([['0', false], ['1', true]]);

it('lets a filter replace the view, with a view only', function (bool $isView, string $canonical) {
    $GLOBALS['filters']['meiliscout/listings/seo_view'] = $isView ? view(['canonical' => $canonical]) : 'nope';

    expect(SeoPolicy::forResult(result(pathListing(), total: 9), BASE)->canonical)->toBe($canonical);
})->with([
    'a view' => [true, 'https://example.test/mine/'],
    'anything else' => [false, BASE],
]);

it('crumbs the facets of the path one by one, each with those before it', function () {
    $GLOBALS['tax_terms'] = [term(3, 'news', 'News &amp; events'), term(4, 'press', 'Press')];

    $crumbs = SeoPolicy::crumbs(result(pathListing(), new ListingState(['tag' => ['php'], 'category' => ['news', 'press']])), BASE);

    expect($crumbs)->toBe([
        ['name' => 'News & events, Press', 'url' => BASE.'in-news,press/'],
        ['name' => 'php', 'url' => BASE.'in-news,press/about-php/'],
    ]);
});

it('says why a view of the path is not indexable', function (array $values, int $total, array $seo, ?string $reason) {
    expect(SeoPolicy::reason(pathListing(['seo' => $seo]), new ListingState($values), $total))->toBe($reason);
})->with([
    'one term, enough results' => [['category' => ['news']], 3, [], null],
    'two facets' => [['category' => ['news'], 'tag' => ['php']], 3, [], null],
    'two values' => [['category' => ['news', 'press']], 30, [], 'values'],
    'too deep' => [['category' => ['news'], 'tag' => ['php']], 30, ['max_depth' => 1], 'depth'],
    'too few' => [['category' => ['news']], 2, [], 'few'],
    'few, but no filter' => [[], 2, [], null],
]);

it('links a value that leads to an indexable view, from its first page', function () {
    $state = new ListingState(['tag' => ['php']], sort: 'date', page: 3);

    $target = SeoPolicy::linkTarget(pathListing(), $state, 'category', 'news', 8);

    expect($target?->values)->toBe(['tag' => ['php'], 'category' => ['news']])
        ->and($target?->page)->toBe(1)
        ->and($target?->sort)->toBe('date');
});

it('links the removal of a selected value, even towards few results', function () {
    $state = new ListingState(['category' => ['news'], 'tag' => ['php']]);

    $target = SeoPolicy::linkTarget(pathListing(), $state, 'category', 'news', 0);

    expect($target?->values)->toBe(['tag' => ['php']]);
});

it('links no value that leads elsewhere', function (string $facet, int $count, array $args) {
    $state = new ListingState(['category' => ['news']]);

    expect(SeoPolicy::linkTarget(pathListing($args), $state, $facet, 'zzz', $count))->toBeNull();
})->with([
    'a second value' => ['category', 30, []],
    'a facet of the query string' => ['color', 30, []],
    'an unknown facet' => ['size', 30, []],
    'too few results' => ['tag', 2, []],
    'a listing without SEO' => ['tag', 30, ['seo' => false]],
]);

it('tidies the spaces a variable leaves, and keeps a template without one', function () {
    expect(SeoPolicy::render('  {a}  and   {b} ', ['a' => '', 'b' => 'B']))->toBe('and B')
        ->and(SeoPolicy::render('', ['a' => 'x']))->toBe('');
});

it('looks rules up in the language\'s locale', function () {
    $languages = new TwoLanguages;
    $languages->now = 'en';
    Languages::use($languages);

    expect(SeoPolicy::locale())->toBe('en_GB');

    $GLOBALS['filters']['meiliscout/listings/seo_locale'] = 'de_DE';
    expect(SeoPolicy::locale())->toBe('de_DE');
});

it('titles a listing after its page, or its post type\'s archive', function () {
    wpStub('get_post_type_object', fn (string $type) => $type === 'post' ? (object) ['labels' => (object) ['name' => 'Posts &amp; co']] : null);

    expect(SeoPolicy::baseTitle(pathListing()))->toBe('Our & projects')
        ->and(SeoPolicy::baseTitle(listing('archive', ['route' => ['archive' => 'post']])))->toBe('Posts & co')
        ->and(SeoPolicy::baseTitle(listing('nowhere')))->toBe('');
});

it('shows a view as the preview reads it', function (array $with, ?string $robots) {
    $array = view($with + ['rule' => new SeoRule('projects', '', '', id: 12)])->toArray();

    expect($array['robots'])->toBe($robots)
        ->and($array['rule'])->toBe(12)
        ->and($array)->toMatchArray(['listing' => 'projects', 'url' => BASE.'page/2/', 'prev' => BASE, 'next' => BASE.'page/3/', 'page' => 2, 'pages' => 3, 'total' => 14]);
})->with([
    'indexable' => [[], 'index, follow'],
    'not indexable' => [['indexable' => false, 'reason' => 'sort'], 'noindex, follow'],
    'a closed site' => [['blogPublic' => false], null],
]);

it('lists the results of the page at their position in the listing', function () {
    $result = result(pathListing(), hits: [['url' => 'https://example.test/a'], ['title' => 'no url'], ['url' => 'https://example.test/b']]);

    expect(StructuredData::itemList(view(), $result))->toBe([
        '@type' => 'ItemList',
        '@id' => BASE.'page/2/#itemlist',
        'url' => BASE.'page/2/',
        'numberOfItems' => 14,
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 7, 'url' => 'https://example.test/a'],
            ['@type' => 'ListItem', 'position' => 8, 'url' => 'https://example.test/b'],
        ],
    ]);
});

it('takes the URLs of the posts when the results are a query', function () {
    $query = new \WP_Query;
    $query->posts = [new \WP_Post(1), new \WP_Post(2)];
    wpStub('get_permalink', fn (\WP_Post $post): string|false => $post->ID === 1 ? 'https://example.test/one' : false);
    $result = new \Pollora\MeiliScout\Listings\Query\ListingResult(pathListing(), new ListingState, $query, [], null);

    expect(array_column(StructuredData::itemList(view(), $result)['itemListElement'], 'url'))->toBe(['https://example.test/one']);
});

it('adds the questions and a breadcrumb to the list of an indexable view', function () {
    wpStub('get_post_ancestors', [2, 1]);
    $view = view(['faq' => [['question' => 'Q?', 'answer' => '<p>A <b>bold</b></p>']], 'crumbs' => [['name' => 'News', 'url' => BASE.'in-news/']]]);

    $graph = StructuredData::graph($view, result(pathListing()), true);

    expect(array_column($graph, '@type'))->toBe(['ItemList', 'FAQPage', 'BreadcrumbList'])
        ->and($graph[1])->toBe(['@type' => 'FAQPage', '@id' => BASE.'page/2/#faq', 'mainEntity' => [['@type' => 'Question', 'name' => 'Q?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'A bold']]]])
        ->and($graph[2]['@id'])->toBe(BASE.'page/2/#breadcrumb')
        ->and(array_column($graph[2]['itemListElement'], 'position'))->toBe([1, 2, 3, 4, 5])
        ->and(array_column($graph[2]['itemListElement'], 'name'))->toBe(['Example', 'Our & projects', 'Our & projects', 'Our & projects', 'News'])
        ->and(array_column($graph[2]['itemListElement'], 'item'))->toBe(['https://example.test/', 'https://example.test/?p=1', 'https://example.test/?p=2', BASE, BASE.'in-news/']);
});

it('has no questions without any, nor a breadcrumb when a plugin has one', function () {
    expect(array_column(StructuredData::graph(view(), result(pathListing()), false), '@type'))->toBe(['ItemList']);
});

it('has no structured data for a view that is not indexed', function (array $with) {
    expect(StructuredData::graph(view($with), result(pathListing()), true))->toBe([]);
})->with([
    'not indexable' => [['indexable' => false]],
    'no canonical' => [['canonical' => null]],
]);

it('lets a filter change the structured data, keeping its pieces only', function (mixed $filtered, array $expected) {
    $GLOBALS['filters']['meiliscout/listings/structured_data'] = $filtered;

    expect(StructuredData::graph(view(), result(pathListing()), false))->toBe($expected);
})->with([
    'pieces and noise' => [[5 => ['@type' => 'Thing'], 6 => 'noise'], [['@type' => 'Thing']]],
    'not a list' => [false, []],
]);
