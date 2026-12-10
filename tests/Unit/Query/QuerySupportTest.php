<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Support;

use Meilisearch\Search\SearchResult;
use Pollora\MeiliScout\Query\DebugHeader;
use Pollora\MeiliScout\Query\MeiliQueryBuilder;
use Pollora\MeiliScout\Query\QueryIntegration;
use Pollora\MeiliScout\Query\QueryLog;
use Pollora\MeiliScout\Query\QuerySupport;
use Pollora\MeiliScout\Query\SearchMemo;
use Pollora\MeiliScout\Query\WPQueryAdapter;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\SearchFallbacks;

beforeEach(function () {
    $this->wpdb = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wp_options'] = ['meiliscout/indexed_post_types' => ['post']];
    // What other tests of the suite leave about the visitor and the site
    unset($GLOBALS['logged_in'], $GLOBALS['post_counts'], $GLOBALS['posts'], $GLOBALS['capabilities'], $GLOBALS['is_admin'], $GLOBALS['doing_ajax']);
    SearchFallbacks::reset();
    QueryLog::reset();
    ClientFactory::reset();
});
afterEach(function () {
    $GLOBALS['wpdb'] = $this->wpdb;
    $GLOBALS['wp_options'] = [];
    SearchFallbacks::reset();
    QueryLog::reset();
    ClientFactory::reset();
});

it('sends to MySQL a query an integration refuses', function (mixed $filtered, ?string $reason) {
    $GLOBALS['filters']['meiliscout/fallback_reason'] = $filtered;

    expect(QuerySupport::check(new WPQueryAdapter(new \WP_Query)))->toBe($reason);
})->with([
    'a reason' => ['wpml_display_as_translated', 'wpml_display_as_translated'],
    'an empty reason' => ['', null],
    'no string' => [true, null],
]);

it('handles the query vars of post types and taxonomies WordPress parsed', function () {
    wpStub('get_post_types', fn (array $args = [], string $output = 'names') => $output === 'objects' ? [(object) ['query_var' => 'film'], (object) ['query_var' => false]] : ['post' => 'post']);
    wpStub('get_taxonomies', fn () => [(object) ['query_var' => 'genre'], (object) ['query_var' => false]]);

    expect(QuerySupport::check(new WPQueryAdapter(new \WP_Query(['film' => 'x', 'genre' => 'y', 'cat' => 3]))))->toBeNull()
        ->and(QuerySupport::check(new WPQueryAdapter(new \WP_Query(['actor' => 'z']))))->toBe('unsupported_arg:actor');
});

it('lists the arguments it translates, taxonomy shortcuts included', function () {
    expect(QuerySupport::translatedVars())->toContain('post__in', 'date_query', 'category_name', 's')
        ->not->toContain('perm');
});

it('reads a zero as a value only for the arguments where it is one', function (array $vars, ?string $reason) {
    // Nothing handled, so every var is judged on whether it is set
    $GLOBALS['filters']['meiliscout/supported_query_vars'] = [];

    expect(QuerySupport::check(new WPQueryAdapter(new \WP_Query($vars))))->toBe($reason);
})->with([
    'post_parent' => [['post_parent' => 0], 'unsupported_arg:post_parent'],
    'has_password' => [['has_password' => false], 'unsupported_arg:has_password'],
    'a zero elsewhere' => [['p' => '0', 'paged' => 0, 'preview' => false], null],
]);

it('takes every status but the excluded ones for any, keeping those named', function () {
    $requested = QuerySupport::requestedStatuses(new WPQueryAdapter(new \WP_Query(['post_status' => ['any', 'trash']])));

    expect($requested)->toBe(['statuses' => ['publish', 'private', 'draft', 'trash'], 'explicit' => false]);
});

it('asks for the statuses listed under All in the admin, and private ones when logged in', function () {
    wpStub('is_user_logged_in', true);
    wpStub('get_post_stati', fn (array $args = []) => match (true) {
        ! empty($args['public']) => ['publish'],
        ! empty($args['protected']) => ! empty($args['show_in_admin_all_list']) ? ['draft'] : ['never'],
        ! empty($args['private']) => ['private'],
        default => [],
    });
    $query = new \WP_Query;
    $query->is_admin = true;

    expect(QuerySupport::requestedStatuses(new WPQueryAdapter($query))['statuses'])->toBe(['publish', 'draft', 'private']);
});

it('sends to MySQL a single post whose status the index does not hold', function (array $vars, int $count, ?string $reason, array $prepared) {
    $GLOBALS['wpdb'] = new class($count)
    {
        public string $posts = 'wp_posts';

        public array $prepared = [];

        public function __construct(private int $count) {}

        public function prepare(string $query, mixed ...$args): string
        {
            $this->prepared[] = [$query, ...$args];

            return $query;
        }

        public function get_var(string $query): string
        {
            return (string) $this->count;
        }
    };
    $query = new \WP_Query($vars);
    $query->is_singular = true;

    expect(QuerySupport::check(new WPQueryAdapter($query)))->toBe($reason)
        ->and($GLOBALS['wpdb']->prepared)->toBe($prepared);
})->with([
    'a draft by id' => [['p' => 4], 1, 'unindexed_status:singular', [['%s', 'publish'], ['ID = %d', 4]]],
    'a published post by name' => [['name' => 'hello'], 0, null, [['%s', 'publish'], ['post_name = %s', 'hello']]],
    'neither id nor name' => [[], 1, null, [['%s', 'publish']]],
]);

it('does not hook a search it cannot make, and counts the queries asking for it', function () {
    $integration = new QueryIntegration(new MeiliQueryBuilder);

    expect(wpCalls('add_filter'))->toBe([['posts_pre_query', [$integration, 'countUnservedQuery'], PHP_INT_MAX, 2]]);

    $query = new \WP_Query(['use_meilisearch' => true]);

    expect($integration->countUnservedQuery(null, $query))->toBeNull()
        ->and($query->meiliscout)->toMatchArray(['served' => false, 'reason' => 'unreachable']);

    SearchFallbacks::flush();

    expect(SearchFallbacks::lastDay()['reasons'])->toBe(['unreachable' => 1])
        ->and(QueryLog::entries())->toHaveCount(1);
});

it('does not count a query that did not ask, or that another plugin answered', function (?array $posts, array $vars) {
    $integration = (new \ReflectionClass(QueryIntegration::class))->newInstanceWithoutConstructor();
    $query = new \WP_Query($vars);

    expect($integration->countUnservedQuery($posts, $query))->toBe($posts)
        ->and(isset($query->meiliscout))->toBeFalse()
        ->and(QueryLog::entries())->toBe([]);
})->with([
    'did not ask' => [null, []],
    'answered' => [[1], ['use_meilisearch' => true]],
]);

it('gives the total of a query for ids without asking MySQL to count', function () {
    $integration = (new \ReflectionClass(QueryIntegration::class))->newInstanceWithoutConstructor();
    $served = new \WP_Query;
    $served->meiliscout = ['found_posts' => 41];

    expect($integration->skipFoundRowsQuery('SELECT FOUND_ROWS()', $served))->toBe('')
        ->and($integration->foundPosts(0, $served))->toBe(41)
        ->and($integration->skipFoundRowsQuery('SELECT FOUND_ROWS()', new \WP_Query))->toBe('SELECT FOUND_ROWS()')
        ->and($integration->foundPosts(7, new \WP_Query))->toBe(7);
});

it('keeps a bounded number of answers, forgetting the oldest', function () {
    $asked = 0;
    $search = function () use (&$asked): SearchResult {
        $asked++;

        return new SearchResult(['hits' => [], 'hitsPerPage' => 1, 'page' => 1, 'totalHits' => 0, 'totalPages' => 0, 'processingTimeMs' => 1, 'query' => '']);
    };

    for ($i = 0; $i <= 50; $i++) {
        SearchMemo::remember('posts', ['offset' => $i], $search);
    }

    SearchMemo::remember('posts', ['offset' => 50], $search);
    expect($asked)->toBe(51);

    SearchMemo::remember('posts', ['offset' => 0], $search);
    expect($asked)->toBe(52);
});

it('writes the search as a curl command without the key', function () {
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test:7700/';

    $curl = QueryLog::curl('my posts', ['q' => "bee's/été"]);

    expect($curl)->toContain("/indexes/my%20posts/search'")
        ->toContain('Bearer $MEILI_SEARCH_KEY')
        ->toContain("--data '{\"q\":\"bee'\\''s/été\"}'");
});

it('keeps the first queries of a request only', function () {
    $query = new \WP_Query;
    $query->meiliscout = ['served' => true];

    for ($i = 0; $i < 205; $i++) {
        QueryLog::record($query);
    }

    QueryLog::record(new \WP_Query);

    expect(QueryLog::entries())->toHaveCount(200);
});

it('says nothing in a header for a request that did not ask for Meilisearch', function () {
    $before = $GLOBALS['wp_query'] ?? null;
    $GLOBALS['wp_query'] = new \WP_Query;

    try {
        DebugHeader::send();

        expect(wpCalls('current_user_can'))->toBe([]);
    } finally {
        $GLOBALS['wp_query'] = $before;
    }
});

it('keeps the reason in the header on one ASCII line', function () {
    expect(DebugHeader::value(['reason' => "unsupported_arg:é\r\nX-Injected: 1"]))->toBe('fallback:unsupported_arg:X-Injected: 1')
        ->and(DebugHeader::value(['served' => true]))->toBe('served')
        ->and(DebugHeader::value([]))->toBe('fallback:unknown');
});
