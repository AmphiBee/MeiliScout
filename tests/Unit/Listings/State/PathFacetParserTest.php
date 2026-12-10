<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\State;

use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Listings\State\PathFacetParser;

use function Pollora\MeiliScout\Tests\Unit\Listings\declareListing;

use Pollora\MeiliScout\Tests\Unit\Listings\FakeLanguage;

use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;

require_once dirname(__DIR__).'/standIns.php';

beforeEach(function () {
    freshSite();
    wpStub('get_permalink', fn (int $post) => "https://example.test/projects-{$post}/");
    wpStub('get_post_type_archive_link', 'https://example.test/archive/');
});
afterEach(fn () => forgetSite());

function routedListing(array $route = ['page' => 5], string $id = 'news'): void
{
    declareListing(['route' => $route, 'facets' => ['category' => ['source' => 'taxonomy:category', 'path' => 'type']]], $id);
}

/** The REQUEST_URI WordPress resolves. */
function stripped(string $uri): string
{
    $_SERVER['REQUEST_URI'] = $uri;
    PathFacetParser::strip(true);

    return $_SERVER['REQUEST_URI'];
}

test('it hooks around WordPress\'s parsing of the request', function () {
    PathFacetParser::boot();

    expect(wpCalls('add_filter'))->toBe([['do_parse_request', [PathFacetParser::class, 'strip'], 1]])
        ->and($GLOBALS['actions']['parse_request'])->toBe([['callback' => [PathFacetParser::class, 'restore'], 'priority' => 0]]);
});

test('facet segments are taken out for WordPress, then put back', function (string $uri, string $seen) {
    routedListing();

    expect(stripped($uri))->toBe($seen)
        ->and(PathFacetParser::listing())->toBe('news');

    PathFacetParser::restore();

    expect($_SERVER['REQUEST_URI'])->toBe($uri);
})->with([
    'a facet' => ['/projects-5/type-news/', '/projects-5/'],
    'its page and query string' => ['/projects-5/type-news/page/3/?q=a', '/projects-5/page/3/?q=a'],
]);

test('whether WordPress parses the request is left alone', function (bool $parse) {
    $_SERVER['REQUEST_URI'] = '/';

    expect(PathFacetParser::strip($parse))->toBe($parse);
})->with([true, false]);

test('another request is left as it came', function (string $uri) {
    routedListing();

    expect(stripped($uri))->toBe($uri)
        ->and(PathFacetParser::listing())->toBeNull();

    // Nothing was kept to put back
    $_SERVER['REQUEST_URI'] = '/elsewhere/';
    PathFacetParser::restore();

    expect($_SERVER['REQUEST_URI'])->toBe('/elsewhere/');
})->with([
    'another page' => ['/about/type-news/'],
    'the listing without a facet' => ['/projects-5/page/2/'],
    'a segment that is no facet' => ['/projects-5/team/'],
]);

test('a child page whose slug looks like a facet keeps its address', function () {
    routedListing();
    wpStub('get_page_by_path', (object) ['ID' => 9]);

    expect(stripped('/projects-5/type-news/'))->toBe('/projects-5/type-news/')
        ->and(wpCalls('get_page_by_path')[0])->toBe(['projects-5/type-news', 'OBJECT', ['page', 'post']]);
});

test('under an archive, a post of its type keeps its address', function () {
    routedListing(['archive' => 'post']);
    wpStub('get_page_by_path', (object) ['ID' => 9]);

    expect(stripped('/archive/type-news/'))->toBe('/archive/type-news/')
        ->and(wpCalls('get_page_by_path')[0])->toBe(['type-news', 'OBJECT', 'post']);
});

test('under an archive without such a post, the segment is a facet', function () {
    routedListing(['archive' => 'post']);

    expect(stripped('/archive/type-news/'))->toBe('/archive/');
});

test('listings that cannot hold facets in the path are passed over', function () {
    DefinitionRegistry::declare('broken', ['post_types' => []]);
    declareListing(['route' => ['page' => 5]], 'plain');
    routedListing();

    expect(stripped('/projects-5/type-news/'))->toBe('/projects-5/')
        ->and(PathFacetParser::listing())->toBe('news');
});

test('the first page is looked for in each language, the language not being known yet', function () {
    $language = new FakeLanguage;
    $language->posts = ['5:en' => 5, '5:fr' => 6];
    Languages::use($language);
    routedListing();

    expect(stripped('/projects-6/type-news/'))->toBe('/projects-6/');
});

test('a language without a translation of the page matches nothing', function () {
    $language = new FakeLanguage;
    Languages::use($language);
    routedListing();

    expect(stripped('/projects-5/type-news/'))->toBe('/projects-5/type-news/');
});

test('a state says what was chosen', function () {
    $state = new ListingState(['c' => ['a']], ['p' => ['min' => 1.0]], 'title', 3, '');

    expect($state->isActive('c'))->toBeTrue()
        ->and($state->isActive('p'))->toBeTrue()
        ->and($state->isActive('x'))->toBeFalse()
        ->and($state->valuesOf('x'))->toBe([])
        ->and($state->rangeOf('x'))->toBe([])
        ->and($state->hasFilters())->toBeTrue()
        ->and((new ListingState(['c' => []], ['p' => []], 'title', 2))->hasFilters())->toBeFalse()
        ->and((new ListingState(search: 'a'))->hasFilters())->toBeTrue()
        ->and($state->onPage(0)->page)->toBe(1)
        ->and($state->onPage(5))->toEqual(new ListingState(['c' => ['a']], ['p' => ['min' => 1.0]], 'title', 5, ''));
});
