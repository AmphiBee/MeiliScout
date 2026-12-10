<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings;

use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Definition\ListingDefinition;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Listings;
use Pollora\MeiliScout\Listings\ListingsServiceProvider;
use Pollora\MeiliScout\Listings\Query\ListingResult;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Listings\Transport\RestController;

require_once __DIR__.'/standIns.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['wp_locale'] = (object) ['month' => [], 'month_abbrev' => [], 'weekday' => [], 'weekday_abbrev' => [], 'meridiem' => []];
    wpStub('wp_interactivity_process_directives', fn (string $html) => $html);
    wpStub('wp_interactivity_state', []);
    wpStub('wp_interactivity_data_wp_context', 'data-wp-context="{}"');
    wpStub('rest_url', fn (string $path) => 'https://example.test/wp-json/'.$path);
    wpStub('get_permalink', fn (int $post) => "https://example.test/page-{$post}/");
    wpStub('wp_safe_redirect', fn (string $url, int $status) => throw new Redirected($url, $status));
});
afterEach(fn () => forgetSite());

test('the module hooks its client, endpoint and canonical checks', function () {
    Listings::boot();

    expect($GLOBALS['actions']['init'][0]['callback'])->toBe([Listings::class, 'registerModule'])
        ->and($GLOBALS['actions']['rest_api_init'][0]['callback'])->toBe([RestController::class, 'routes'])
        ->and($GLOBALS['actions']['template_redirect'][0])->toBe(['callback' => [Listings::class, 'redirectToCanonical'], 'priority' => 0])
        ->and($GLOBALS['actions']['wp'])->toContain(['callback' => [Listings::class, 'checkPath'], 'priority' => -1]);
});

test('the client and the default look are registered under their handles', function () {
    wpStub('plugins_url', fn (string $path) => 'https://example.test/plugin/'.$path);

    Listings::registerModule();

    expect(wpCalls('wp_register_style')[0][0])->toBe(Listings::STYLE)
        ->and(wpCalls('wp_register_style')[0][1])->toBe('https://example.test/plugin/build/listings/style.css')
        ->and(wpCalls('wp_add_inline_style')[0])->toBe([Listings::STYLE, ''])
        ->and(wpCalls('wp_register_script_module')[0][0])->toBe(Listings::MODULE)
        ->and(wpCalls('wp_register_script_module')[0][1])->toBe('https://example.test/plugin/build/listings/view.js');
});

/**
 * A listing already run for this page: the shared WP_Query stand-in has no loop to print.
 *
 * @param  array<string, mixed>  $args
 */
function printable(array $args = []): void
{
    $result = new ListingResult(declareListing($args), new ListingState, null, [], null);

    \Closure::bind(fn () => Listings::$results['news'] = [$result, 'https://example.test/'], null, Listings::class)();
}

test('a listing is rendered once per request, with its script and look', function () {
    declareListing();

    $first = Listings::result('news');

    expect(Listings::result('news'))->toBe($first)
        ->and($first[1])->toBe('https://example.test/')
        ->and(wpCalls('wp_enqueue_script_module'))->toBe([[Listings::MODULE]])
        ->and(wpCalls('wp_enqueue_style'))->toBe([[Listings::STYLE]]);
});

test('another state and first page may be asked for, forgetting the result already run', function () {
    declareListing();
    Listings::result('news');

    Listings::setRequest('news', new ListingState(page: 4), 'https://example.test/other/');
    $result = Listings::result('news');

    expect($result[0]->state->page)->toBe(4)
        ->and($result[1])->toBe('https://example.test/other/');
});

test('a listing that cannot be served has no result', function () {
    DefinitionRegistry::declare('broken', ['post_types' => []]);

    expect(Listings::result('broken'))->toBeNull()
        ->and(Listings::result('unknown'))->toBeNull()
        ->and(wpCalls('wp_enqueue_script_module'))->toBe([]);
});

test('only an administrator is told why a listing does not show', function (string $id, string $message) {
    DefinitionRegistry::declare('broken', ['post_types' => []]);

    expect(Listings::render($id))->toBe('')
        ->and(Listings::part($id, 'total'))->toBe('')
        ->and(Listings::form($id))->toBe('');

    wpStub('current_user_can', fn (string $capability) => $capability === 'manage_options');

    expect(Listings::render($id))->toStartWith('<div class="meiliscout-listing-error" role="alert">')->toContain($message);
})->with([
    'an unknown one' => ['unknown', 'no listing &quot;unknown&quot; is declared'],
    'an invalid one' => ['broken', 'post_types is required.'],
]);

test('a listing prints its markup, its directives processed', function () {
    printable();
    wpStub('wp_interactivity_process_directives', fn (string $html) => 'processed:'.$html);

    expect(Listings::render('news'))->toStartWith('processed:<div id="')->toContain('data-meiliscout="listing"');
});

test('the search field may be left out', function () {
    printable();

    expect(Listings::render('news'))->toContain('type="search"');

    Listings::forget();
    printable();

    expect(Listings::render('news', ['search' => false]))->not->toContain('type="search"');
});

test('a part carries the listing\'s form the first time only', function () {
    printable();

    $first = Listings::part('news', 'total');
    $second = Listings::part('news', 'total');

    expect($first)->toContain('<form')->toContain('data-meiliscout-part="total"')
        ->and($second)->not->toContain('<form')->toContain('data-meiliscout-part="total"')
        ->and(Listings::form('news'))->toBe('');
});

test('the form may be printed on its own', function () {
    printable();

    expect(Listings::form('news'))->toContain('<form');
});

test('an unknown part is explained to an administrator only', function () {
    printable();

    expect(Listings::part('news', 'nope'))->toBe('');

    wpStub('current_user_can', true);

    expect(Listings::part('news', 'nope'))->toContain('Unknown listing part &quot;nope&quot;');
});

test('a listing printed from inside itself prints nothing', function () {
    printable();
    $inner = null;
    wpStub('wp_interactivity_process_directives', function (string $html) use (&$inner) {
        $inner ??= Listings::render('news');

        return $html;
    });

    expect(Listings::render('news'))->not->toBe('')
        ->and($inner)->toBe('')
        // Once done, it may be printed again
        ->and(Listings::render('news'))->not->toBe('');
});

test('the default look is loaded unless the site turned it off', function (?bool $setting, ?bool $filtered, int $times) {
    if ($setting !== null) {
        $GLOBALS['wp_options']['meiliscout/listings_styles'] = $setting ?: 0;
    }
    if ($filtered !== null) {
        $GLOBALS['filters']['meiliscout/listings/load_styles'] = $filtered;
    }

    Listings::enqueueStyle();

    expect(wpCalls('wp_enqueue_style'))->toHaveCount($times);
})->with([
    'by default' => [null, null, 1],
    'turned off' => [false, null, 0],
    'the filter has the last word' => [true, false, 0],
]);

/** @param array<string, list<string>> $origins */
function palette(array $origins): void
{
    wpStub('wp_get_global_settings', array_map(fn (array $slugs): array => array_map(fn (string $slug): array => ['slug' => $slug], $slugs), $origins));
}

test('the palette lists the theme\'s colors, then the site\'s and WordPress\'s, a slug once', function () {
    wpStub('wp_get_global_settings', [
        'default' => [['slug' => 'black', 'color' => '#000'], ['slug' => 'brand', 'color' => '#111']],
        'theme' => [['slug' => 'brand', 'name' => 'Brand', 'color' => '#f00'], ['slug' => '']],
        'custom' => [['slug' => 'mine']],
    ]);

    expect(Listings::palette())->toBe([
        ['slug' => 'brand', 'name' => 'Brand', 'color' => '#f00'],
        ['slug' => 'mine', 'name' => 'mine', 'color' => ''],
        ['slug' => 'black', 'name' => 'black', 'color' => '#000'],
    ])->and(array_column(Listings::palette(false), 'slug'))->toBe(['brand', 'mine'])
        ->and(wpCalls('wp_get_global_settings')[0])->toBe([['color', 'palette']]);
});

test('each color of the look takes the theme\'s usual slug', function (array $slugs, array $detected) {
    palette(['theme' => $slugs, 'default' => ['white', 'black']]);

    expect(Listings::detectedColors())->toBe($detected);
})->with([
    'the first candidate wins' => [['accent', 'primary', 'base', 'contrast'], ['accent' => 'primary', 'accent-contrast' => 'base', 'text' => 'contrast', 'background' => 'base']],
    'no accent: the text\'s' => [['contrast', 'base'], ['accent-contrast' => 'base', 'text' => 'contrast', 'background' => 'base', 'accent' => 'contrast']],
    'no accent nor background' => [['foreground'], ['text' => 'foreground', 'accent' => 'foreground']],
    'nothing, WordPress\'s defaults being ignored' => [[], []],
]);

test('the colors are declared on the kit\'s elements, the settings over the theme', function () {
    palette(['theme' => ['primary', 'contrast']]);
    $GLOBALS['wp_options']['meiliscout/listings_colors'] = [
        'accent' => '#abc',
        'text' => 'preset:My Slug!',
        'background' => 'red;}body{',
        'unknown' => '#fff',
        'accent-contrast' => 12,
    ];

    expect(Listings::themeColors())->toBe(':where('.Listings::KIT_SCOPE.'){--meiliscout-palette-accent:#abc;--meiliscout-palette-text:var(--wp--preset--color--myslug);}');
});

test('a filtered color cannot end the declaration', function () {
    $GLOBALS['filters']['meiliscout/listings/theme_colors'] = [
        'muted' => 'rgb(1 2 3)',
        'border' => 'red}',
        'accent' => 'red;x:y',
        'Bad Token' => 'blue',
    ];

    expect(Listings::themeColors())->toBe(':where('.Listings::KIT_SCOPE.'){--meiliscout-palette-muted:rgb(1 2 3);}');
});

test('the state is the request\'s query string and page', function (array $vars, bool $front, int $page) {
    $_SERVER['QUERY_STRING'] = 'q=shop';
    wpStub('get_query_var', fn (string $name) => $vars[$name] ?? '');
    wpStub('is_front_page', $front);

    $state = Listings::requestState(declareListing());

    expect($state->search)->toBe('shop')->and($state->page)->toBe($page);
})->with([
    'paged' => [['paged' => '3'], false, 3],
    'a static front page' => [['page' => '2'], true, 2],
    'page elsewhere is not the listing\'s' => [['page' => '2'], false, 1],
]);

function pathListing(array $extra = []): ListingDefinition
{
    return declareListing($extra + ['route' => ['page' => 5], 'facets' => ['category' => ['source' => 'taxonomy:category', 'path' => 'type']]]);
}

test('facets in the path are read after the listing\'s first page', function (string $uri, string $paged, int $page) {
    $_SERVER['REQUEST_URI'] = $uri;
    wpStub('get_query_var', fn (string $name) => $name === 'paged' ? $paged : '');

    $state = Listings::requestState(pathListing());

    expect($state->valuesOf('category'))->toBe(['news'])->and($state->page)->toBe($page);
})->with([
    'the page of the path' => ['/page-5/type-news/page/4/', '2', 4],
    'else WordPress\'s' => ['/page-5/type-news/', '2', 2],
    'the first' => ['/page-5/type-news/?x=1', '', 1],
]);

test('a path outside the listing leaves the query string alone to speak', function () {
    $_SERVER['REQUEST_URI'] = '/elsewhere/type-news/';

    expect(Listings::requestState(pathListing())->values)->toBe([]);
});

test('the first page is the route\'s page or archive, else the current address without its page', function (array $route, string $request, string $base) {
    wpStub('get_post_type_archive_link', fn (string $type) => "https://example.test/{$type}-archive/");
    $GLOBALS['wp'] = new \WP;
    $GLOBALS['wp']->request = $request;

    expect(Listings::baseUrl(declareListing(['route' => $route])))->toBe($base);
})->with([
    'a page' => [['page' => 5], '', 'https://example.test/page-5/'],
    'a post' => [['post' => 7], '', 'https://example.test/page-7/'],
    'an archive' => [['archive' => 'post'], '', 'https://example.test/post-archive/'],
    // The home_url() stand-in adds no slash of its own
    'the current address' => [[], 'team/news/page/3', 'https://example.testteam/news/'],
    'the home\'s pagination' => [[], 'page/3', 'https://example.test/'],
]);

test('the route\'s page is its translation, and none gives no address', function () {
    $language = new FakeLanguage('fr');
    $language->posts = ['5:fr' => 6];
    Languages::use($language);

    expect(Listings::routePost(declareListing(['route' => ['page' => 5]])))->toBe(6)
        ->and(Listings::routePost(declareListing(['route' => ['page' => 9]], 'b')))->toBe(0)
        ->and(Listings::baseUrl(DefinitionRegistry::get('b')))->toBe('')
        ->and(Listings::routePost(declareListing(['route' => ['archive' => 'post']], 'c')))->toBeNull();
});

test('the routed listings are the ones of this page or archive', function () {
    DefinitionRegistry::declare('broken', ['post_types' => []]);
    declareListing(['route' => ['page' => 5]], 'here');
    declareListing(['route' => ['page' => 6]], 'there');
    declareListing(['route' => ['archive' => 'post']], 'archive');
    declareListing([], 'anywhere');
    wpStub('is_singular', true);
    wpStub('get_queried_object_id', 5);

    expect(array_column(Listings::routed(), 'id'))->toBe(['here']);

    wpStub('is_singular', false);
    wpStub('is_post_type_archive', fn (string $type) => $type === 'post');

    expect(array_column(Listings::routed(), 'id'))->toBe(['archive']);
});

function onRoute(string $uri, string $query = '', string $method = 'GET'): void
{
    wpStub('is_singular', true);
    wpStub('get_queried_object_id', 5);
    $_SERVER['REQUEST_URI'] = $uri.($query === '' ? '' : '?'.$query);
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['REQUEST_METHOD'] = $method;
}

test('a listing\'s address is redirected to its canonical form', function (string $method) {
    declareListing(['route' => ['page' => 5], 'facets' => ['color' => ['source' => 'meta:color']]]);
    onRoute('/page-5/', 'color=red,blue', $method);

    expect(fn () => Listings::redirectToCanonical())->toThrow(Redirected::class, 'https://example.test/page-5/?color=blue,red')
        ->and(wpCalls('wp_safe_redirect')[0][1])->toBe(301)
        ->and(wpCalls('wp_safe_redirect')[0][2])->toBe('MeiliScout')
        ->and(wpCalls('remove_action'))->toBe([['template_redirect', 'redirect_canonical']]);
})->with(['GET', 'HEAD']);

test('a canonical address is not redirected, but WordPress\'s own redirect is still turned off', function () {
    declareListing(['route' => ['page' => 5], 'facets' => ['color' => ['source' => 'meta:color']]]);
    onRoute('/page-5/', 'color=blue,red');

    Listings::redirectToCanonical();

    expect(wpCalls('wp_safe_redirect'))->toBe([])
        ->and(wpCalls('remove_action'))->toHaveCount(1);
});

test('a posted form and a page without a listing are left to WordPress', function (string $method, array $listing) {
    declareListing($listing + ['facets' => ['color' => ['source' => 'meta:color']]]);
    onRoute('/page-5/', 'color=red,blue', $method);

    Listings::redirectToCanonical();

    expect(wpCalls('wp_safe_redirect'))->toBe([])->and(wpCalls('remove_action'))->toBe([]);
})->with([
    'POST' => ['POST', ['route' => ['page' => 5]]],
    'no route' => ['GET', []],
]);

function notFoundQuery(): object
{
    return $GLOBALS['wp_query'] = new class
    {
        public bool $missing = false;

        public function set_404(): void
        {
            $this->missing = true;
        }
    };
}

test('a 404 is sent whole', function () {
    $query = notFoundQuery();

    Listings::notFound();

    expect($query->missing)->toBeTrue()
        ->and(wpCalls('status_header'))->toBe([[404]])
        ->and(wpCalls('nocache_headers'))->toHaveCount(1)
        ->and(wpCalls('remove_action'))->toBe([['template_redirect', 'redirect_canonical']]);
});

/** A listing with a facet in the path, requested at a URI, on a multilingual site. */
function pathRequest(string $uri, FakeLanguage $language): object
{
    $language->posts = ['5:en' => 5, '5:fr' => 6];
    Languages::use($language);
    pathListing();
    onRoute($uri);

    return notFoundQuery();
}

test('a term of this language, or of none, is served', function (string $language) {
    $adapter = new FakeLanguage;
    $adapter->terms = ['news' => wpTerm(1, 'news')];
    $adapter->termLanguages = ['news' => $language];
    $query = pathRequest('/page-5/type-news/', $adapter);

    Listings::checkPath();

    expect($query->missing)->toBeFalse()->and(wpCalls('wp_safe_redirect'))->toBe([]);
})->with(['en', '']);

test('a value that is no term, or terms of two languages, are a 404', function (string $uri) {
    $adapter = new FakeLanguage;
    $adapter->terms = ['news' => wpTerm(1, 'news'), 'actu' => wpTerm(2, 'actu')];
    $adapter->termLanguages = ['news' => 'en', 'actu' => 'fr'];
    $query = pathRequest($uri, $adapter);

    Listings::checkPath();

    expect($query->missing)->toBeTrue();
})->with([
    'no such term' => ['/page-5/type-nothing/'],
    'two languages' => ['/page-5/type-actu,news/'],
]);

test('another language\'s term is sent to that language\'s view', function () {
    $adapter = new FakeLanguage;
    $adapter->terms = ['actu' => wpTerm(2, 'actu')];
    $adapter->termLanguages = ['actu' => 'fr'];
    pathRequest('/page-5/type-actu/', $adapter);

    expect(fn () => Listings::checkPath())->toThrow(Redirected::class, 'https://example.test/page-6/type-actu/')
        ->and($adapter->current)->toBe('en');
});

test('another language without the page is a 404', function () {
    $adapter = new FakeLanguage;
    $adapter->terms = ['actu' => wpTerm(2, 'actu')];
    $adapter->termLanguages = ['actu' => 'de'];
    $query = pathRequest('/page-5/type-actu/', $adapter);

    Listings::checkPath();

    expect($query->missing)->toBeTrue()->and(wpCalls('wp_safe_redirect'))->toBe([]);
});

test('a path that is not the listing\'s, or a listing without path facets, is not checked', function (string $uri, array $facets) {
    declareListing(['route' => ['page' => 5], 'facets' => $facets]);
    onRoute($uri);
    $query = notFoundQuery();

    Listings::checkPath();

    expect($query->missing)->toBeFalse()->and(wpCalls('status_header'))->toBe([]);
})->with([
    'another path' => ['/other/', ['category' => ['source' => 'taxonomy:category', 'path' => 'type']]],
    'no path facet' => ['/page-5/type-nothing/', []],
]);

// The module's provider and the functions themes call

function listingsOn(): void
{
    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = true;
}

test('the module runs when turned on, on a WordPress new enough', function (bool $enabled, ?string $version, ?string $reason) {
    if ($enabled) {
        listingsOn();
    }
    $GLOBALS['wp_version'] = $version;

    expect(ListingsServiceProvider::unavailable())->toBe($reason);
})->with([
    'off' => [false, '7.0', 'disabled'],
    'too old' => [true, '6.8.3', 'wordpress_version'],
    'the minimum' => [true, '6.9', null],
    'unknown version' => [true, null, null],
]);

test('the theme functions render nothing while the module is off', function () {
    require_once dirname(__DIR__, 3).'/src/Listings/functions.php';
    meiliscout_register_listing('news', ['post_types' => ['post']]);

    ob_start();
    meiliscout_listing('news');
    meiliscout_facet('news', 'x');

    expect(ob_get_clean())->toBe('')
        ->and(meiliscout_get_listing('news'))->toBe('')
        ->and(meiliscout_get_listing_part('news', 'total'))->toBe('')
        ->and(DefinitionRegistry::has('news'))->toBeTrue();
});

test('the theme functions print the listing and its parts', function (string $function, array $args, string $part) {
    require_once dirname(__DIR__, 3).'/src/Listings/functions.php';
    listingsOn();
    printable(['facets' => ['color' => ['source' => 'meta:color']]]);

    ob_start();
    $function('news', ...$args);

    expect(ob_get_clean())->toContain($part);
})->with([
    'the listing' => ['meiliscout_listing', [], 'data-meiliscout="listing"'],
    'a part' => ['meiliscout_listing_part', ['sort'], 'data-meiliscout-part="sort"'],
    'a facet' => ['meiliscout_facet', ['color'], 'data-meiliscout-part="facet"'],
    'the active filters' => ['meiliscout_active_filters', [], 'data-meiliscout-part="active"'],
    'the results' => ['meiliscout_listing_results', [], 'data-meiliscout-part="results"'],
    'the pagination' => ['meiliscout_pagination', [], 'data-meiliscout-part="pagination"'],
]);

test('the provider boots the listings only when they can run', function (bool $enabled) {
    if ($enabled) {
        listingsOn();
    }

    (new \ReflectionClass(ListingsServiceProvider::class))->newInstanceWithoutConstructor()->register();

    $hooked = array_column($GLOBALS['actions']['init'] ?? [], 'callback');

    expect(function_exists('meiliscout_register_listing'))->toBeTrue()
        // The index's fields are watched either way
        ->and($GLOBALS['actions'])->toHaveKey('wp_loaded')
        ->and(in_array([Listings::class, 'registerModule'], $hooked, true))->toBe($enabled);
})->with([true, false]);
