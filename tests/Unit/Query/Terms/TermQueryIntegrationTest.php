<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms;

use Meilisearch\Client;
use Pollora\MeiliScout\Query\QueryLog;
use Pollora\MeiliScout\Query\Terms\TermQueryBuilder;
use Pollora\MeiliScout\Query\Terms\TermQueryIntegration;
use Pollora\MeiliScout\Query\Terms\TermQuerySupport;
use Pollora\MeiliScout\Query\Terms\TermSqlFilters;
use Pollora\MeiliScout\Services\SearchFallbacks;

require_once __DIR__.'/termFixtures.php';

beforeEach(function () {
    $this->wpdb = $GLOBALS['wpdb'] ?? null;
    $this->errorLog = ini_set('error_log', '/dev/null');
    $GLOBALS['wp_options'] = [
        'meiliscout/indexed_taxonomies' => ['category'],
        'meiliscout/last_indexing_structure' => ['taxonomies' => ['category']],
        'meiliscout/schema_version' => ['taxonomies' => 4, 'posts' => 6],
        'meiliscout/active_indexes' => ['taxonomies' => 'site_terms', 'posts' => 'site_posts'],
    ];
    SearchFallbacks::reset();
    QueryLog::reset();
    TermSqlFilters::reset();
    databaseTerms();
});
afterEach(function () {
    ini_set('error_log', (string) $this->errorLog);
    $GLOBALS['wpdb'] = $this->wpdb;
    $GLOBALS['wp_options'] = [];
    SearchFallbacks::reset();
    QueryLog::reset();
    TermSqlFilters::reset();
});

function termIntegration(?Client $client): TermQueryIntegration
{
    $reflection = new \ReflectionClass(TermQueryIntegration::class);
    $integration = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('client')->setValue($integration, $client);
    $reflection->getProperty('builder')->setValue($integration, new TermQueryBuilder);

    return $integration;
}

/** @param  array<string, mixed>  $vars */
function askingTermQuery(array $vars = []): ParsedTermQuery
{
    return ParsedTermQuery::with(['use_meilisearch' => true, 'taxonomy' => ['category'], 'fields' => 'ids', ...$vars]);
}

/** @return array<string, int> the fallbacks recorded in this request */
function recordedFallbacks(): array
{
    SearchFallbacks::flush();

    return SearchFallbacks::lastDay()['reasons'];
}

it('hooks terms_pre_query last', function () {
    $integration = new TermQueryIntegration;

    expect(wpCalls('add_filter'))->toContain(['terms_pre_query', [$integration, 'interceptQuery'], PHP_INT_MAX, 2]);
});

it('serves the terms from the active taxonomies index, and says what it did', function () {
    $query = askingTermQuery();
    $client = termClient($this, [[termHit(3), termHit(4)]], $searches);

    expect(termIntegration($client)->interceptQuery(null, $query))->toBe([3, 4])
        ->and($searches[0]['index'])->toBe('site_terms')
        ->and($query->meiliscout)->toMatchArray(['served' => true, 'reason' => null, 'index' => 'site_terms', 'found' => 2])
        ->and($query->meiliscout['params']['filter'])->toBe("taxonomy IN ['category']")
        ->and($query->meiliscout['time'])->toBeFloat()
        ->and(QueryLog::entries()[0])->toMatchArray(['kind' => 'terms', 'served' => true, 'found_posts' => 2, 'main' => false])
        ->and(recordedFallbacks())->toBe([]);
});

it('reports the total of a count as what it found', function () {
    $query = askingTermQuery(['fields' => 'count']);

    expect(termIntegration(termClient($this, [[]], $searches, 12))->interceptQuery(null, $query))->toBe('12')
        ->and($query->meiliscout['found'])->toBe(12);
});

it('leaves what another plugin answered', function () {
    $query = askingTermQuery();

    expect(termIntegration(termClient($this, [], $searches))->interceptQuery([8], $query))->toBe([8])
        ->and($searches)->toBe([])
        ->and(isset($query->meiliscout))->toBeFalse();
});

it('forgets the previous run of a query that no longer asks', function () {
    $query = askingTermQuery(['use_meilisearch' => false]);
    $query->meiliscout = ['served' => true];

    expect(termIntegration(null)->interceptQuery(null, $query))->toBeNull()
        ->and(isset($query->meiliscout))->toBeFalse()
        ->and(recordedFallbacks())->toBe([]);
});

it('runs on MySQL and records why', function (string $reason, \Closure $arrange) {
    [$client, $query] = $arrange->call($this);

    expect(termIntegration($client)->interceptQuery(null, $query))->toBeNull()
        ->and($query->meiliscout)->toMatchArray(['served' => false, 'reason' => $reason])
        ->and(recordedFallbacks())->toBe(['terms:'.$reason => 1])
        ->and(QueryLog::entries()[0]['reason'])->toBe($reason);
})->with([
    'Meilisearch unreachable' => ['unreachable', fn () => [null, askingTermQuery()]],
    'an old index' => ['schema_too_old', function () {
        $GLOBALS['wp_options']['meiliscout/schema_version'] = ['taxonomies' => 3];

        return [termClient($this, []), askingTermQuery()];
    }],
    'a taxonomy not indexed' => ['unindexed_taxonomy:genre', fn () => [termClient($this, []), askingTermQuery(['taxonomy' => ['category', 'genre']])]],
    'an untranslatable argument' => ['unsupported_compare:LIKE', fn () => [termClient($this, []), askingTermQuery(['name__like' => 'a'])]],
    'a broken translation' => ['build_error', function () {
        wpStub('wp_parse_id_list', fn () => throw new \RuntimeException('boom'));

        return [termClient($this, []), askingTermQuery(['include' => [1]])];
    }],
    'a failing search' => ['engine_error', fn () => [termClient($this, [new \RuntimeException('down')]), askingTermQuery()]],
    'too many terms' => ['too_many_terms', function () {
        $GLOBALS['wp_options']['meiliscout/max_total_hits'] = 1;

        return [termClient($this, [[termHit(1)]]), askingTermQuery()];
    }],
]);

it('runs on MySQL a query whose SQL a plugin changed', function () {
    $before = $GLOBALS['wp_filter'] ?? null;
    $GLOBALS['wp_filter'] = ['terms_clauses' => (object) ['callbacks' => [10 => [['function' => 'my_language_filter']]]]];
    $query = askingTermQuery();
    TermSqlFilters::open($query);
    wpStub('current_filter', 'terms_clauses');
    TermSqlFilters::given(['where' => 'a']);
    TermSqlFilters::returned(['where' => 'a AND b']);

    try {
        expect(termIntegration(termClient($this, []))->interceptQuery(null, $query))->toBeNull()
            ->and($query->meiliscout['reason'])->toBe('sql_filter:terms_clauses');
    } finally {
        $GLOBALS['wp_filter'] = $before;
    }
});

it('reads the terms of object_ids from the posts index before searching the terms', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wpdb'] = termDatabase([postRow(1)]);
    wpStub('get_taxonomy', fn () => postTaxonomy('post'));
    wpStub('is_object_in_taxonomy', true);
    $client = termClient($this, [[['ID' => 1, 'taxonomies' => ['category' => [['term_id' => 7]]]]], [termHit(7)]], $searches);

    expect(termIntegration($client)->interceptQuery(null, askingTermQuery(['object_ids' => ['1']])))->toBe([7])
        ->and(array_column($searches, 'index'))->toBe(['site_posts', 'site_terms'])
        ->and($searches[1]['params']['filter'])->toContain('term_id IN [7]');
});

it('checks every taxonomy the site has terms in when none is queried', function (array $used, ?string $reason) {
    $GLOBALS['wpdb'] = termDatabase(column: $used);

    expect(TermQuerySupport::check(ParsedTermQuery::with(), []))->toBe($reason);
})->with([
    'all indexed' => [['category'], null],
    'one missing' => [['category', 'nav_menu'], 'unindexed_taxonomy:nav_menu'],
]);

it('only holds the taxonomies both configured and indexed by the last full indexation', function (mixed $structure, array $queryable) {
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['category', 'post_tag'];
    $GLOBALS['wp_options']['meiliscout/last_indexing_structure'] = $structure;

    expect(TermQuerySupport::queryableTaxonomies())->toBe($queryable);
})->with([
    'both' => [['taxonomies' => ['post_tag', 'genre']], ['post_tag']],
    'never indexed' => [[], []],
    'an unreadable record' => ['nope', []],
]);
