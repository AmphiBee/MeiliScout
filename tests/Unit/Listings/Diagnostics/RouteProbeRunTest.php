<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Diagnostics;

use Pollora\MeiliScout\Listings\Diagnostics\RouteProbe;
use Pollora\MeiliScout\Listings\Language\Languages;

use const Pollora\MeiliScout\Tests\SeoArea\BASE;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\listingEngine;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\term;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once dirname(__DIR__).'/Seo/support.php';
require_once __DIR__.'/listingEngine.php';

const FRAGMENT = 'https://example.test/wp-json/meiliscout/v1/listings/projects/fragment';

function probed()
{
    return listing('projects', ['route' => ['page' => 5], 'facets' => ['category' => ['source' => 'taxonomy:category', 'path' => 'in']]]);
}

/**
 * The site as it should answer; $broken replaces an answer, by URL.
 */
function site(array $broken = []): void
{
    wpStub('wp_remote_get', function (string $url) use ($broken): mixed {
        $answer = fn (int $code, string $body = '', array $headers = []): array => ['response' => ['code' => $code], 'body' => $body, 'headers' => $headers];

        return $broken[$url] ?? match (true) {
            str_starts_with($url, FRAGMENT) => $answer(200, '<div data-wp-router-region="x"></div>'),
            str_contains($url, 'meiliscout-no-such-term') => $answer(404),
            $url === BASE.'in-press,news/' => $answer(301, headers: ['location' => BASE.'in-news,press/']),
            default => $answer(200),
        };
    });
}

beforeEach(function () {
    isolate();
    $GLOBALS['terms'] = [3 => term(3, 'news', 'News'), 4 => term(4, 'press', 'Press')];
    wpStub('get_permalink', BASE);
    wpStub('rest_url', fn (string $path): string => 'https://example.test/wp-json/'.$path);
    wpStub('add_query_arg', fn (array $args, string $url): string => $url.'?'.implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($args), $args)));
    listingEngine(['taxonomies.category.tree' => ['3' => 4, '4' => 2]]);
    site();
});
afterEach(fn () => restore());

it('asks for the first page, its fragment, a view, a term that is none and two values out of order', function () {
    $probes = RouteProbe::run(probed());

    expect(array_map(fn (array $probe): array => [$probe['label'], $probe['url'], $probe['expected'], $probe['ok']], $probes))->toBe([
        ['First page', BASE, 200, true],
        ['Fragment', FRAGMENT.'?url=%2Fprojects%2F', 200, true],
        ['category=news', BASE.'in-news/', 200, true],
        ['category=meiliscout-no-such-term', BASE.'in-meiliscout-no-such-term/', 404, true],
        ['category=press,news', BASE.'in-press,news/', 301, true],
    ])
        ->and(array_keys($probes[0]))->toBe(['label', 'url', 'expected', 'status', 'ok', 'note'])
        // Redirections are read, not followed
        ->and(wpCalls('wp_remote_get')[0][1])->toMatchArray(['redirection' => 0, 'timeout' => 20]);
});

it('fails a fragment without a router region', function () {
    site([FRAGMENT.'?url=%2Fprojects%2F' => ['response' => ['code' => 200], 'body' => '<div></div>', 'headers' => []]]);

    expect(RouteProbe::run(probed())[1])->toMatchArray(['ok' => false, 'status' => 200, 'note' => 'No router region in the fragment.']);
});

it('fails a redirection to another address than the canonical one', function () {
    site([BASE.'in-press,news/' => ['response' => ['code' => 301], 'body' => '', 'headers' => ['location' => BASE]]]);

    expect(RouteProbe::run(probed())[4])->toMatchArray(['ok' => false, 'status' => 301, 'note' => '→ '.BASE]);
});

it('fails an answer with another status', function () {
    site([BASE => ['response' => ['code' => 500], 'body' => '', 'headers' => []]]);

    expect(RouteProbe::run(probed())[0])->toMatchArray(['expected' => 200, 'status' => 500, 'ok' => false, 'note' => '']);
});

it('says why a request could not be made', function () {
    site([BASE => new \WP_Error('http_request_failed', 'Connection refused')]);

    expect(RouteProbe::run(probed())[0])->toMatchArray(['status' => 0, 'ok' => false, 'note' => 'Connection refused']);
});

it('has no view to ask for a facet without values, but still asks for the 404', function () {
    listingEngine([]);

    expect(array_column(RouteProbe::run(probed()), 'expected'))->toBe([200, 200, 404]);
});

it('names the language to the fragment', function () {
    Languages::use(new TwoLanguages);

    expect(RouteProbe::run(probed(), 'en')[1]['url'])->toBe(FRAGMENT.'?url=%2Fprojects%2F&lang=en');
});

it('asks nothing of a listing without a route or a first page', function () {
    expect(RouteProbe::run(listing('loose')))->toBe([]);

    wpStub('get_permalink', '');

    expect(RouteProbe::run(probed()))->toBe([])
        ->and(wpCalls('wp_remote_get'))->toBe([]);
});
