<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Meilisearch\Client;
use Pollora\MeiliScout\Services\TaxonomySingleIndexer;

require_once __DIR__.'/indexingDoubles.php';

const TERM_DOCUMENTS = 'example_test_taxonomies';

function termIndexerOn(?Client $client, ?PlainTerms $indexable = null): TaxonomySingleIndexer
{
    $indexer = new TaxonomySingleIndexer;
    inject($indexer, 'client', $client);
    inject($indexer, 'indexable', $indexable ?? new PlainTerms);

    return $indexer;
}

function termLog(TaxonomySingleIndexer $indexer): array
{
    return array_map(static fn (array $entry): string => "{$entry['type']}: {$entry['message']}", $indexer->getOperationLog()['operations']);
}

beforeEach(function () {
    freshIndexingState();
    update_option('meiliscout/indexed_taxonomies', ['category']);
});

afterEach(fn () => restoreIndexingState());

test('a term of an indexed taxonomy is written to the terms index', function () {
    $GLOBALS['terms'][3] = aTerm(3, name: 'News');
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    expect($indexer->indexTerm(3))->toBeTrue()
        ->and($calls[0])->toBe(['create', TERM_DOCUMENTS, ['primaryKey' => 'term_id']])
        ->and(callsOf($calls, 'add'))->toBe([[TERM_DOCUMENTS, [['term_id' => 3, 'name' => 'News']]]])
        ->and(termLog($indexer))->toBe(["success: Item 'News' (ID: 3) indexed successfully"]);
});

test('a term of another taxonomy is not written', function () {
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    expect($indexer->indexTerm(aTerm(3, 'post_tag', 'Tips')))->toBeTrue()
        ->and($calls)->toBe([])
        ->and(termLog($indexer))->toBe(["info: Item 'Tips' is not configured for indexing"]);
});

test('a term that cannot be read is an error', function (mixed $answer) {
    wpStub('get_term', $answer);
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    expect($indexer->indexTerm(9))->toBeFalse()
        ->and($indexer->lastError())->toBe('Term with ID 9 not found')
        ->and($calls)->toBe([]);
})->with([
    'unknown' => [null],
    'a WordPress error' => [new \WP_Error('invalid', 'Invalid.')],
]);

test('a removed term is deleted from the terms index', function () {
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    expect($indexer->removeTerm(3))->toBeTrue()
        ->and($calls)->toBe([['delete', TERM_DOCUMENTS, 3]]);
});

test('a batch takes terms, ids and rows, and counts what it leaves out', function () {
    $GLOBALS['terms'][2] = aTerm(2);
    $GLOBALS['terms'][3] = aTerm(3);
    $indexable = new PlainTerms(unreadable: [3]);
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    $statistics = $indexer->indexTerms([
        aTerm(1),
        ['term_id' => '2'],
        3,
        aTerm(4, 'post_tag'),
        ['term_id' => 99],
        ['name' => 'no id'],
        100,
    ], $indexable);

    expect($statistics)->toBe(['indexed' => 2, 'skipped' => 1, 'errors' => 4])
        ->and($indexable->preloaded)->toBe([[1, 2, 3]])
        ->and($indexable->cleared)->toBe(1)
        ->and(array_column(callsOf($calls, 'add')[0][1], 'term_id'))->toBe([1, 2])
        ->and(termLog($indexer))->toContain('error: Failed to format term 3: unreadable meta');
});

test('a batch with nothing to index asks nothing of Meilisearch', function (array $terms, array $expected) {
    expect(termIndexerOn(null)->indexTerms($terms, null))->toBe($expected);
})->with([
    'no term' => [[], ['indexed' => 0, 'skipped' => 0, 'errors' => 0]],
    'another taxonomy' => [[aTerm(1, 'post_tag')], ['indexed' => 0, 'skipped' => 1, 'errors' => 0]],
]);

test('a batch Meilisearch refuses counts every term of it as an error', function () {
    $client = fakeEngine($this, $calls, failures: ['addDocuments' => new \RuntimeException('refused')]);
    $indexer = termIndexerOn($client);

    expect($indexer->indexTerms([aTerm(1), aTerm(2)], null))->toBe(['indexed' => 0, 'skipped' => 0, 'errors' => 2])
        ->and($indexer->lastError())->toBe('Batch indexing failed: refused');
});

test('the terms index is checked once for all the batches of a run', function () {
    $indexer = termIndexerOn(fakeEngine($this, $calls, existing: [TERM_DOCUMENTS]));

    $indexer->indexTerms([aTerm(1)], null);
    update_option('meiliscout/index_settings_hash/'.TERM_DOCUMENTS, 'stale');
    $indexer->indexTerms([aTerm(2)], null);

    expect(array_column($calls, 0))->toBe(['settings', 'add', 'add']);
});

test('a taxonomy is indexed with all its terms, empty ones included', function () {
    wpStub('get_terms', [aTerm(1), aTerm(2)]);
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    expect($indexer->indexTaxonomy('category'))->toBe(['indexed' => 2, 'skipped' => 0, 'errors' => 0])
        ->and(wpCalls('get_terms')[0][0])->toBe(['taxonomy' => 'category', 'hide_empty' => false, 'number' => 0]);
});

test('a taxonomy that is not indexed reads no term', function () {
    $indexer = termIndexerOn(null);

    expect($indexer->indexTaxonomy('post_tag'))->toBe(['indexed' => 0, 'skipped' => 0, 'errors' => 0])
        ->and(wpCalls('get_terms'))->toBe([]);
});

test('terms WordPress cannot list are one error', function () {
    wpStub('get_terms', new \WP_Error('invalid_taxonomy', 'Invalid taxonomy.'));
    $indexer = termIndexerOn(null);

    expect($indexer->indexTaxonomy('category'))->toBe(['indexed' => 0, 'skipped' => 0, 'errors' => 1])
        ->and($indexer->lastError())->toBe("Failed to get terms for taxonomy 'category': Invalid taxonomy.");
});

test('re-indexing all terms adds up every indexed taxonomy', function () {
    update_option('meiliscout/indexed_taxonomies', ['category', 'post_tag']);
    wpStub('get_terms', fn (array $args) => $args['taxonomy'] === 'category'
        ? [aTerm(1), aTerm(2, 'genre'), 404]
        : [aTerm(3, 'post_tag')]);
    $indexer = termIndexerOn(fakeEngine($this, $calls));

    expect($indexer->reindexAllTerms())->toBe(['indexed' => 2, 'skipped' => 1, 'errors' => 1])
        ->and(termLog($indexer))->toContain('success: Re-indexed all terms: 4 terms processed (2 indexed, 1 skipped, 1 errors)');
});

test('the indexable is the one a plugin substituted for terms', function () {
    $GLOBALS['filters']['meiliscout/indexables'] = [new PlainPosts, new PlainTerms];
    $indexer = new TaxonomySingleIndexer;
    inject($indexer, 'client', fakeEngine($this, $calls));

    $indexer->indexTerm(aTerm(1, name: 'News'));
    $indexer->flushLogs();

    expect(callsOf($calls, 'add'))->toBe([[TERM_DOCUMENTS, [['term_id' => 1, 'name' => 'News']]]])
        ->and(get_option('meiliscout/taxonomy_single_indexer_log')['operations'])->toHaveCount(1);
});

test('the generic entry point names a term it does not know by its id', function () {
    $indexer = termIndexerOn(null);

    expect($indexer->indexItem(404))->toBeTrue()
        ->and(termLog($indexer))->toBe(["info: Item 'Term ID: 404' is not configured for indexing"]);
});
