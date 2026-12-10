<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Commands;

use Pollora\MeiliScout\Commands\BenchListingsCommand;
use Pollora\MeiliScout\Commands\CheckListingsCommand;
use Pollora\MeiliScout\Commands\CheckQueriesCommand;
use Pollora\MeiliScout\Commands\CheckSuggestCommand;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\keyRoutes;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\searchAnswer;

require_once dirname(__DIR__).'/Listings/wordpress.php';
require_once dirname(__DIR__).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_version'] = '6.9';
    $GLOBALS['wp_locale'] = (object) ['month' => [], 'month_abbrev' => [], 'weekday' => [], 'weekday_abbrev' => [], 'meridiem' => []];
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = true;
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test';
    wpStub('WP_CLI::colorize', fn (string $text) => $text);
});

afterEach(fn () => leaveSite());

/**
 * @return list<string> What the command printed
 */
function printed(): array
{
    return array_column(wpCalls('WP_CLI::line'), 0);
}

function listing(string $id, array $args = []): void
{
    DefinitionRegistry::declare($id, $args + ['post_types' => ['post'], 'transport' => 'client', 'client_card' => '<h2></h2>']);
}

/**
 * A Meilisearch whose listings count $total posts.
 */
function counting(int $total): FakeMeili
{
    return (new FakeMeili(keyRoutes() + [
        'POST /multi-search' => ['results' => [['hits' => [], 'estimatedTotalHits' => $total], ['hits' => []]]],
        'POST /indexes/example_test_posts/search' => searchAnswer(facets: ['post_type' => ['post' => 3]]),
        'POST /indexes/example_test_taxonomies/search' => searchAnswer(),
    ]))->install();
}

it('bench refuses a module that does not run, an unknown listing and a listing without a route', function (array $options, string $id, string $message) {
    $GLOBALS['wp_options'] = $options + $GLOBALS['wp_options'];
    listing('news');

    expect(fn () => (new BenchListingsCommand)([$id], []))->toThrow(\RuntimeException::class, $message)
        ->and(wpCalls('WP_CLI\Utils\format_items'))->toBe([]);
})->with([
    'off' => [['meiliscout/listings_enabled' => false], 'news', 'The listings module does not run'],
    'unknown' => [[], 'nothing', 'nothing'],
    'no route' => [[], 'news', 'The listing has no route'],
]);

it('check-listings says why the module does not run', function () {
    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = false;

    expect(fn () => (new CheckListingsCommand)([], []))->toThrow(\RuntimeException::class, 'The listings module does not run (disabled)');
});

it('check-listings refuses a listing that is not declared', function () {
    counting(0);

    expect(fn () => (new CheckListingsCommand)([], ['listing' => 'nothing']))->toThrow(\RuntimeException::class, 'No listing "nothing" is declared.');
});

it('check-listings passes a listing whose counts agree with MySQL', function () {
    counting(0);
    listing('news');

    (new CheckListingsCommand)([], ['skip-http' => true]);

    expect(printed()[0])->toBe('%Bnews%n (php)')
        ->and(implode("\n", printed()))->toContain('OK       counts: total 0 (MySQL 0), 0 values')
        ->and(wpCalls('WP_CLI::halt'))->toBe([]);
});

it('check-listings fails when a count differs from MySQL', function () {
    counting(4);
    listing('news');

    (new CheckListingsCommand)([], ['skip-http' => true]);

    expect(implode("\n", printed()))->toContain('DIFF     counts: total 4 (MySQL 0)')
        ->and(wpCalls('WP_CLI::halt'))->toBe([[1]]);
});

it('check-listings fails an invalid definition without counting it, in JSON too', function () {
    $meili = counting(0);
    listing('broken', ['post_types' => ['unindexed']]);

    (new CheckListingsCommand)([], ['format' => 'json']);
    $report = json_decode(printed()[0], true)[0];

    expect($report['id'])->toBe('broken')
        ->and($report['valid'])->toBeFalse()
        ->and($report['parity'])->toBe([])
        ->and($report['http'])->toBe([])
        ->and($meili->sent('POST', '/multi-search'))->toBe([])
        ->and(wpCalls('WP_CLI::halt'))->toBe([[1]]);
});

it('check-listings asks the pages of a listing over HTTP and fails on a wrong status', function (int $status, array $halts) {
    counting(0);
    listing('news', ['route' => ['page' => 5]]);
    wpStub('get_permalink', 'https://example.test/news/');
    wpStub('get_post_status', 'publish');
    wpStub('rest_url', fn (string $path) => 'https://example.test/wp-json/'.$path);
    wpStub('add_query_arg', fn (array $query, string $url) => $url.'?'.http_build_query($query));
    wpStub('wp_remote_get', ['response' => []]);
    wpStub('wp_remote_retrieve_response_code', $status);
    wpStub('wp_remote_retrieve_header', '');
    wpStub('wp_remote_retrieve_body', '<div data-wp-router-region></div>');

    (new CheckListingsCommand)([], []);
    $output = implode("\n", printed());

    expect($output)->toContain('First page: '.$status)
        ->and(wpCalls('wp_remote_get')[0][0])->toBe('https://example.test/news/')
        ->and(wpCalls('wp_remote_get')[1][0])->toStartWith('https://example.test/wp-json/meiliscout/v1/listings/news/fragment?')
        ->and(wpCalls('WP_CLI::halt'))->toBe($halts);
})->with(['answering' => [200, []], 'broken' => [500, [[1]]]]);

it('check-queries refuses arguments that are not a JSON object', function () {
    expect(fn () => (new CheckQueriesCommand)([], ['args' => 'cat=3']))->toThrow(\RuntimeException::class, '--args must be a JSON object');
});

it('check-queries compares the query given, and passes when MySQL answers it', function () {
    (new CheckQueriesCommand)([], ['args' => '{"cat":3}']);

    expect(printed()[0])->toStartWith('FALLBACK  {"cat":3}')->toEndWith('[0/0]')
        ->and(printed()[1])->toBe('          · not intercepted')
        ->and(printed()[3])->toBe('FALLBACK 1')
        ->and(wpCalls('WP_CLI::halt'))->toBe([]);
});

it('check-queries fails when a comparison errors', function () {
    // The stand-in WP_Term_Query has no query(): any term comparison errors
    (new CheckQueriesCommand)([], ['args' => '{}', 'terms' => true, 'format' => 'json']);
    $report = json_decode(printed()[0], true);

    expect($report['tally'])->toBe(['ERROR' => 1])
        ->and($report['results'][0]['case'])->toBe('{}')
        ->and(wpCalls('WP_CLI::halt'))->toBe([[1]]);
});

it('check-suggest warns when no search field is declared', function () {
    (new CheckSuggestCommand)([], []);

    expect(wpCalls('WP_CLI::warning')[0][0])->toStartWith('No search field with suggestions is declared')
        ->and(printed())->toBe([]);
});

it('check-suggest refuses a field that is not declared', function () {
    expect(fn () => (new CheckSuggestCommand)([], ['suggest' => 'nothing']))->toThrow(\RuntimeException::class, 'No search field "nothing" is declared.');
});

it('check-suggest prints each source with its documents', function () {
    counting(0);
    SuggestRegistry::declare('site', ['sources' => [['type' => 'posts', 'post_types' => ['post']]]]);

    (new CheckSuggestCommand)([], []);

    expect(printed()[0])->toStartWith('%Bsite%n (php, ')
        ->and(implode("\n", printed()))->toContain('post — 3 documents, default');
});

it('check-suggest fails an invalid field, in JSON too', function () {
    counting(0);
    SuggestRegistry::declare('broken', ['sources' => []]);

    (new CheckSuggestCommand)([], ['format' => 'json']);
    $report = json_decode(printed()[0], true)[0];

    expect($report['valid'])->toBeFalse()
        ->and(wpCalls('WP_CLI::halt'))->toBe([[1]]);
});
