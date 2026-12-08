<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use Pollora\MeiliScout\Contracts\Indexable;
use Pollora\MeiliScout\Services\ActivityLog;
use Pollora\MeiliScout\Services\Indexer;
use Pollora\MeiliScout\Services\IndexingLogger;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\MeilisearchUnavailableException;
use Pollora\MeiliScout\Services\PostSingleIndexer;
use Pollora\MeiliScout\Services\TaxonomySingleIndexer;

require_once __DIR__.'/indexingDoubles.php';

const POSTS_INDEX = 'example_test_posts';
const TERMS_INDEX = 'example_test_taxonomies';

/** Keeps the batches it is given, and says all of them were indexed. */
final class BatchRecordingPostIndexer extends PostSingleIndexer
{
    /** @var list<array{index: string, items: int}> */
    public array $batches = [];

    /** @var list<int> */
    public array $single = [];

    public function __construct() {}

    public function indexPosts(array $posts, ?Indexable $indexable): array
    {
        $this->batches[] = ['index' => $indexable->getIndexName(), 'items' => count($posts)];

        return ['indexed' => count($posts), 'skipped' => 0, 'errors' => 0];
    }

    public function indexPost(int|\WP_Post $post): bool
    {
        $this->single[] = $post;

        return true;
    }
}

final class BatchRecordingTermIndexer extends TaxonomySingleIndexer
{
    /** @var list<int> */
    public array $batches = [];

    public function __construct() {}

    public function indexTerms(array $terms, ?Indexable $indexable): array
    {
        $this->batches[] = count($terms);

        return ['indexed' => count($terms), 'skipped' => 0, 'errors' => 0];
    }
}

/** Documents of another plugin: its own index name, no database behind it. */
final class Manuals implements Indexable
{
    public function __construct(private array $items = [], private bool $broken = false) {}

    public function getIndexName(): string
    {
        return 'manuals';
    }

    public function getPrimaryKey(): string
    {
        return 'id';
    }

    public function getIndexSettings(): array
    {
        return [];
    }

    public function getItems(?int $offset = null, ?int $limit = null): iterable
    {
        if ($this->broken) {
            throw new \RuntimeException('manuals unavailable');
        }

        return $this->items;
    }

    public function formatForIndexing(mixed $item): array
    {
        return $item === 'bad' ? throw new \RuntimeException('bad manual') : ['id' => $item];
    }

    public function formatForSearch(array $hit): mixed
    {
        return $hit;
    }
}

/** The logger of a run, without its files. */
function runLogger($test, ?object &$seen = null): IndexingLogger
{
    $seen = (object) ['entries' => [], 'progress' => [], 'completed' => [], 'sessions' => 0];
    $logger = (fn () => $this->createMock(IndexingLogger::class))->call($test);
    $logger->method('initializeSession')->willReturnCallback(function () use ($seen): string {
        $seen->sessions++;

        return 'session-token';
    });
    $logger->method('log')->willReturnCallback(function (string $type, string $message) use ($seen): void {
        $seen->entries[] = "{$type}: {$message}";
    });
    $logger->method('progress')->willReturnCallback(function (array $progress) use ($seen): void {
        $seen->progress[] = $progress;
    });
    $logger->method('complete')->willReturnCallback(function (string $status) use ($seen): void {
        $seen->completed[] = $status;
    });

    return $logger;
}

/**
 * @param  list<Indexable>  $indexables
 */
function bulkIndexer(?Client $client, IndexingLogger $logger, array $indexables, ?PostSingleIndexer $posts = null, ?TaxonomySingleIndexer $terms = null): Indexer
{
    $indexer = (new \ReflectionClass(Indexer::class))->newInstanceWithoutConstructor();
    inject($indexer, 'client', $client);
    inject($indexer, 'logger', $logger);
    inject($indexer, 'indexables', $indexables);
    inject($indexer, 'postSingleIndexer', $posts ?? new BatchRecordingPostIndexer);
    inject($indexer, 'taxonomySingleIndexer', $terms ?? new BatchRecordingTermIndexer);

    return $indexer;
}

beforeEach(function () {
    freshIndexingState();
    fakeWpdb(variables: [5, 3, 5, 3]);
    update_option('meiliscout/indexed_post_types', ['post']);
    update_option('meiliscout/indexed_taxonomies', ['category']);
});

afterEach(fn () => freshIndexingState());

test('an update creates the missing indexes, sends their settings and the items in batches', function () {
    $GLOBALS['filters']['meiliscout/bulk_batch_size'] = 2;
    $client = fakeEngine($this, $calls, existing: [TERMS_INDEX]);
    $posts = new BatchRecordingPostIndexer;
    $terms = new BatchRecordingTermIndexer;
    $indexer = bulkIndexer($client, runLogger($this, $seen), [new PlainPosts([1, 2, 3, 4, 5]), new PlainTerms([1, 2, 3])], $posts, $terms);

    $indexer->index();

    expect(callsOf($calls, 'create'))->toBe([[POSTS_INDEX, ['primaryKey' => 'ID']]])
        ->and(array_column(callsOf($calls, 'settings'), 0))->toBe([POSTS_INDEX, TERMS_INDEX])
        ->and(array_column($posts->batches, 'items'))->toBe([2, 2, 1])
        ->and($terms->batches)->toBe([2, 1])
        ->and(callsOf($calls, 'swap'))->toBe([])
        ->and(callsOf($calls, 'drop'))->toBe([])
        ->and($seen->completed)->toBe(['completed'])
        ->and($seen->entries)->toContain('info: Batch of 2 items processed (2 indexed, 0 skipped)')
        ->toContain('info: Last batch of 1 items processed (1 indexed, 0 skipped)')
        ->toContain('success: Total of 5 items indexed for '.POSTS_INDEX)
        ->toContain('success: Total of 3 items indexed for '.TERMS_INDEX);
});

test('an update removes the posts whose status left the index and the documents of deleted content', function () {
    update_option('meiliscout/index_private', true);
    $client = fakeEngine($this, $calls, existing: [POSTS_INDEX], documents: [['ID' => 8], ['ID' => 9]]);
    fakeWpdb(columns: [['8']], variables: [0]);
    $indexer = bulkIndexer($client, runLogger($this, $seen), [new PlainPosts]);

    $indexer->index();

    $deletions = array_column(callsOf($calls, 'deleteMany'), 1);
    expect($deletions[0]['filter'])->toStartWith("post_status NOT IN ['publish'")
        ->and($deletions[1])->toBe([9])
        ->and($seen->entries)->toContain('info: 1 documents of deleted content removed from '.POSTS_INDEX);
});

test('a failure to remove deleted content is logged and does not fail the run', function () {
    $client = fakeEngine($this, $calls, existing: [POSTS_INDEX], failures: ['getDocuments' => new \RuntimeException('timeout')]);

    bulkIndexer($client, runLogger($this, $seen), [new PlainPosts])->index();

    expect($seen->entries)->toContain('error: Failed to remove the documents of deleted content: timeout')
        ->and($seen->completed)->toBe(['completed']);
});

test('a finished run records the structure indexed and an entry in the activity log', function () {
    update_option('meiliscout/indexed_meta_keys', ['price']);
    $client = fakeEngine($this, $calls);

    bulkIndexer($client, runLogger($this), [new PlainPosts([1, 2])])->index();

    $structure = get_option('meiliscout/last_indexing_structure');
    $entry = ActivityLog::all()[0];

    expect($structure)->toMatchArray(['post_types' => ['post'], 'taxonomies' => ['category'], 'meta_keys' => ['price'], 'statuses' => ['publish'], 'searchable' => null])
        ->and($structure['last_indexed'])->toBeString()
        ->and($entry)->toMatchArray(['operation' => 'full.update', 'status' => 'success', 'items' => 2, 'indexes' => [POSTS_INDEX], 'error' => null])
        ->and(IndexNames::active('posts'))->toBe(POSTS_INDEX)
        ->and(get_option('meiliscout/meta_value_flags_run', 'gone'))->toBe('gone');
});

test('the progress of a rebuild goes from pending to done, through the swap', function () {
    $GLOBALS['filters']['meiliscout/bulk_batch_size'] = 2;
    $client = fakeEngine($this, $calls);

    bulkIndexer($client, runLogger($this, $seen), [new PlainPosts([1, 2, 3])])->index(true);

    $states = array_map(static fn (array $progress): array => [$progress['indexes'][POSTS_INDEX]['state'], $progress['indexes'][POSTS_INDEX]['done']], $seen->progress);

    expect($states)->toBe([['pending', 0], ['running', 0], ['running', 2], ['swapping', 3], ['done', 3]])
        ->and($seen->progress[0]['mode'])->toBe('rebuild')
        ->and($seen->progress[0]['indexes'][POSTS_INDEX])->toMatchArray(['kind' => 'posts', 'total' => 5]);
});

test('the progress tells what each index holds and how much of it there is', function () {
    $client = fakeEngine($this, $calls);

    bulkIndexer($client, runLogger($this, $seen), [new PlainPosts, new PlainTerms, new Manuals])->index();

    $indexes = $seen->progress[0]['indexes'];

    expect($seen->progress[0]['mode'])->toBe('update')
        ->and(array_column($indexes, 'kind'))->toBe(['posts', 'terms', 'other'])
        ->and(array_column($indexes, 'total'))->toBe([5, 3, null]);
});

test('a rebuild writes aside, swaps the new index in, then drops the old one', function () {
    $client = fakeEngine($this, $calls, existing: [POSTS_INDEX]);
    $posts = new BatchRecordingPostIndexer;

    bulkIndexer($client, runLogger($this, $seen), [new PlainPosts([1])], $posts)->index(true);

    $rebuild = POSTS_INDEX.IndexNames::REBUILD_SUFFIX;

    expect(array_map(static fn (array $call): array => $call[0] === 'swap' ? $call : [$call[0], $call[1]], $calls))->toBe([
        ['create', $rebuild],
        ['settings', $rebuild],
        ['swap', [[POSTS_INDEX, $rebuild]]],
        ['drop', $rebuild],
    ])
        ->and($posts->batches[0]['index'])->toBe($rebuild)
        ->and(IndexNames::target('posts'))->toBe(POSTS_INDEX)
        ->and($seen->entries)->toContain('info: Rebuilt index swapped in for '.POSTS_INDEX);
});

test('a rebuild drops what an interrupted one left, and creates the index the swap needs', function () {
    $rebuild = POSTS_INDEX.IndexNames::REBUILD_SUFFIX;
    $client = fakeEngine($this, $calls, existing: [$rebuild]);

    bulkIndexer($client, runLogger($this), [new PlainPosts])->index(true);

    expect(array_values(array_filter(array_map(static fn (array $call): ?string => in_array($call[0], ['drop', 'create'], true) ? "{$call[0]} {$call[1]}" : null, $calls))))
        ->toBe(["drop {$rebuild}", "create {$rebuild}", 'create '.POSTS_INDEX, "drop {$rebuild}"]);
});

test('the posts saved during a rebuild are indexed again once the new index is in', function () {
    wpStub('get_posts', [11, '12']);
    $client = fakeEngine($this, $calls);
    $posts = new BatchRecordingPostIndexer;

    bulkIndexer($client, runLogger($this, $seen), [new PlainPosts], $posts)->index(true);

    $query = wpCalls('get_posts')[0][0];

    expect($posts->single)->toBe([11, 12])
        ->and($query)->toMatchArray(['post_type' => ['post'], 'post_status' => ['publish'], 'posts_per_page' => -1, 'fields' => 'ids', 'suppress_filters' => true])
        ->and($query['date_query'][0])->toMatchArray(['column' => 'post_modified_gmt', 'inclusive' => true])
        ->and($query['date_query'][0]['after'])->toMatch('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/')
        ->and($seen->entries)->toContain('info: 2 posts saved during the rebuild indexed again');
});

test('rebuilding terms indexes no post again', function () {
    $client = fakeEngine($this, $calls);

    bulkIndexer($client, runLogger($this), [new PlainTerms])->index(true);

    expect(wpCalls('get_posts'))->toBe([]);
});

test('an index named by its own indexable is emptied and written in place, not swapped', function () {
    $client = fakeEngine($this, $calls, existing: ['manuals']);

    bulkIndexer($client, runLogger($this), [new Manuals(['a'])])->index(true);

    expect(array_column($calls, 0))->toBe(['drop', 'create', 'settings', 'add'])
        ->and($calls[1])->toBe(['create', 'manuals', ['primaryKey' => 'id']])
        ->and($calls[3])->toBe(['add', 'manuals', [['id' => 'a']]]);
});

test('documents of another indexable that cannot be formatted are counted out', function () {
    $client = fakeEngine($this, $calls);

    bulkIndexer($client, runLogger($this, $seen), [new Manuals(['a', 'bad', 'c'])])->index();

    expect(callsOf($calls, 'add'))->toBe([['manuals', [['id' => 'a'], ['id' => 'c']]]])
        ->and($seen->entries)->toContain('error: Error formatting an item: bad manual')
        ->toContain('info: Last batch of 3 items processed (2 indexed, 0 skipped)')
        ->and(ActivityLog::all()[0]['items'])->toBe(2);
});

test('a batch Meilisearch refuses counts nothing as indexed', function () {
    $client = fakeEngine($this, $calls, failures: ['addDocuments' => new \RuntimeException('payload too large')]);

    bulkIndexer($client, runLogger($this, $seen), [new Manuals(['a', 'b'])])->index();

    expect($seen->entries)->toContain('error: Error during batch indexing: payload too large')
        ->and(ActivityLog::all()[0]['items'])->toBe(0);
});

test('a failed run is logged, closed as an error, and thrown to the caller', function () {
    $client = fakeEngine($this, $calls);
    $indexer = bulkIndexer($client, runLogger($this, $seen), [new Manuals(broken: true)]);

    expect(fn () => $indexer->index())->toThrow(\RuntimeException::class, 'manuals unavailable');

    expect($seen->completed)->toBe(['error'])
        ->and($seen->entries)->toContain('error: Error during indexing: manuals unavailable')
        ->and(ActivityLog::all()[0])->toMatchArray(['operation' => 'full.update', 'status' => 'error', 'error' => 'manuals unavailable']);
});

test('an index that cannot be looked up for another reason than its absence stops the run', function () {
    $client = fakeEngine($this, $calls, failures: ['getIndex' => meiliError(401)]);
    $indexer = bulkIndexer($client, runLogger($this), [new PlainPosts]);

    expect(fn () => $indexer->index())->toThrow(ApiException::class, 'HTTP 401');
    expect(callsOf($calls, 'create'))->toBe([]);
});

test('without Meilisearch, nothing starts', function (\Closure $operation) {
    $indexer = bulkIndexer(null, runLogger($this, $seen), [new PlainPosts]);

    expect(fn () => $operation($indexer))->toThrow(MeilisearchUnavailableException::class);
    expect($seen->sessions)->toBe(0);
})->with([
    'a full indexation' => [fn (Indexer $indexer) => $indexer->index()],
    'a chunk' => [fn (Indexer $indexer) => $indexer->indexChunk(0, 10)],
    'a purge' => [fn (Indexer $indexer) => $indexer->purge()],
    'deleting legacy indexes' => [fn (Indexer $indexer) => $indexer->deleteLegacyIndexes()],
    'deleting orphans' => [fn (Indexer $indexer) => $indexer->deleteAllOrphans()],
]);

test('searches move to the indexes a run built, and whoever listens is told', function () {
    update_option('meiliscout/last_indexing_structure', ['post_types' => []]);
    $indexer = bulkIndexer(fakeEngine($this), runLogger($this, $seen), [new PlainPosts, new Manuals]);

    $indexer->activate();

    expect(IndexNames::active('posts'))->toBe(POSTS_INDEX)
        ->and(IndexNames::active('taxonomies'))->toBe('taxonomies')
        ->and(wpCalls('do_action'))->toBe([['meiliscout/indexes_activated', ['posts']]])
        ->and($seen->entries)->toBe(['success: Searches now use '.POSTS_INDEX]);
});

test('the meta value flags of a run replace those of what it indexed only', function () {
    update_option('meiliscout/meta_value_flags', ['old' => ['empty' => true]]);
    update_option('meiliscout/term_meta_value_flags', ['kept' => ['empty' => true]]);
    update_option('meiliscout/meta_value_flags_run', ['new' => ['numeric' => true]]);
    update_option('meiliscout/term_meta_value_flags_run', []);

    bulkIndexer(fakeEngine($this), runLogger($this), [new PlainPosts])->activate();

    expect(get_option('meiliscout/meta_value_flags'))->toBe(['new' => ['numeric' => true]])
        ->and(get_option('meiliscout/term_meta_value_flags'))->toBe(['kept' => ['empty' => true]]);
});

test('indexes already in place are not announced again', function () {
    bulkIndexer(fakeEngine($this), runLogger($this, $seen), [new PlainPosts, new PlainTerms])->activate();

    expect($seen->entries)->toBe([])
        ->and(wpCalls('do_action'))->toBe([['meiliscout/indexes_activated', ['posts', 'taxonomies']]]);
});

test('the indexes searches left are deleted once, then forgotten', function () {
    update_option('meiliscout/legacy_indexes', ['posts', 'taxonomies']);
    $indexer = bulkIndexer(fakeEngine($this, $calls), runLogger($this), []);

    expect($indexer->deleteLegacyIndexes())->toBe(['posts', 'taxonomies'])
        ->and($calls)->toBe([['drop', 'posts'], ['drop', 'taxonomies']])
        ->and(IndexNames::legacyIndexes())->toBe([]);
});

test('after a chunked run, the orphans of every index are deleted', function () {
    fakeWpdb(columns: [['1'], ['1']]);
    $client = fakeEngine($this, $calls, documents: [['ID' => 1, 'term_id' => 1], ['ID' => 2, 'term_id' => 3]]);

    bulkIndexer($client, runLogger($this), [new PlainPosts, new PlainTerms, new Manuals])->deleteAllOrphans();

    expect(callsOf($calls, 'deleteMany'))->toBe([[POSTS_INDEX, [2]], [TERMS_INDEX, [3]]]);
});

test('a purge deletes the index of every indexable', function () {
    $indexer = bulkIndexer(fakeEngine($this, $calls), runLogger($this, $seen), [new PlainPosts, new Manuals]);

    $indexer->purge();

    expect($calls)->toBe([['drop', POSTS_INDEX], ['drop', 'manuals']])
        ->and($seen->sessions)->toBe(1)
        ->and($seen->entries)->toContain('success: Purge completed successfully');
});

test('a purge that fails is logged and thrown', function () {
    $client = fakeEngine($this, $calls, failures: ['deleteIndex' => new \RuntimeException('denied')]);
    $indexer = bulkIndexer($client, runLogger($this, $seen), [new PlainPosts]);

    expect(fn () => $indexer->purge())->toThrow(\RuntimeException::class, 'denied');
    expect($seen->entries)->toContain('error: Error during purge: denied');
});

test('a first chunk records the structure, cleans the statuses and asks for its own share of items', function () {
    $GLOBALS['filters']['meiliscout/bulk_batch_size'] = 2;
    $indexable = new PlainPosts([1, 2, 3]);
    $posts = new BatchRecordingPostIndexer;
    $client = fakeEngine($this, $calls);

    bulkIndexer($client, runLogger($this, $seen), [$indexable], $posts)->indexChunk(0, 3);

    expect($indexable->asked)->toBe([[0, 3]])
        ->and(callsOf($calls, 'create'))->toBe([[POSTS_INDEX, ['primaryKey' => 'ID']]])
        ->and(callsOf($calls, 'deleteMany'))->toHaveCount(1)
        ->and(array_column($posts->batches, 'items'))->toBe([2, 1])
        ->and($GLOBALS['runtime_flushes'] ?? 0)->toBeGreaterThanOrEqual(2)
        ->and(get_option('meiliscout/last_indexing_structure'))->toBeArray()
        ->and(get_option('meiliscout/meta_value_flags_run'))->toBe([])
        ->and($seen->completed)->toBe(['completed'])
        ->and($seen->entries)->toContain('info: Batch of 2 items processed (2 indexed, 0 skipped) - Progress: 2/3')
        ->toContain('success: Chunk total: 3 items indexed for '.POSTS_INDEX);
});

test('a later chunk neither records the structure, cleans the statuses nor empties the index', function () {
    $indexable = new PlainPosts([4]);
    $client = fakeEngine($this, $calls, existing: [POSTS_INDEX]);

    bulkIndexer($client, runLogger($this), [$indexable])->indexChunk(3, 3);

    expect(array_column($calls, 0))->toBe(['settings'])
        ->and($indexable->asked)->toBe([[3, 3]])
        ->and(get_option('meiliscout/last_indexing_structure', 'none'))->toBe('none');
});

test('a chunk asked to clear empties the index and creates it again', function () {
    $client = fakeEngine($this, $calls, existing: [POSTS_INDEX]);

    bulkIndexer($client, runLogger($this), [new PlainPosts])->indexChunk(0, 3, true);

    expect(array_column($calls, 0))->toBe(['drop', 'create', 'settings']);
});

test('a failed chunk is closed as an error and thrown', function () {
    $indexer = bulkIndexer(fakeEngine($this), runLogger($this, $seen), [new Manuals(broken: true)]);

    expect(fn () => $indexer->indexChunk(0, 10))->toThrow(\RuntimeException::class, 'manuals unavailable');
    expect($seen->completed)->toBe(['error'])
        ->and($seen->entries)->toContain('error: Error during chunk indexing: manuals unavailable');
});

test('the batch size is the admin\'s when it is a positive number', function (mixed $setting, int $size) {
    update_option('meiliscout/bulk_batch_size', $setting);

    expect(Indexer::batchSize())->toBe($size);
})->with([
    'set' => ['25', 25],
    'zero' => [0, Indexer::DEFAULT_BATCH_SIZE],
    'negative' => [-3, Indexer::DEFAULT_BATCH_SIZE],
    'text' => ['many', Indexer::DEFAULT_BATCH_SIZE],
]);

test('the total counts the posts of the indexed types and statuses, and the terms of the indexed taxonomies', function () {
    update_option('meiliscout/indexed_post_types', ['post', 'page']);
    $wpdb = fakeWpdb(variables: ['7', '4']);

    expect(bulkIndexer(null, runLogger($this), [])->getTotalCount())->toBe(11)
        ->and($wpdb->queries[0]['sql'])->toContain('FROM wp_posts WHERE post_type IN (%s,%s) AND post_status IN (%s)')
        ->and($wpdb->queries[0]['values'])->toBe(['post', 'page', 'publish'])
        ->and($wpdb->queries[1]['sql'])->toContain('COUNT(DISTINCT t.term_id)')
        ->and($wpdb->queries[1]['values'])->toBe(['category']);
});

test('nothing is counted, nor asked of the database, when nothing is indexed', function () {
    $GLOBALS['wp_options'] = [];
    $wpdb = fakeWpdb();

    expect(bulkIndexer(null, runLogger($this), [])->getTotalCount())->toBe(0)
        ->and($wpdb->queries)->toBe([]);
});

test('a change since the last indexation is told apart by what changed', function (string $key, \Closure $change, array $expected) {
    update_option('meiliscout/last_indexing_structure', [
        'post_types' => ['post'],
        'taxonomies' => ['category'],
        'meta_keys' => ['price'],
        'term_meta_keys' => ['color'],
        'searchable' => null,
        'statuses' => ['publish'],
        'last_indexed' => '2026-10-01 10:00:00',
    ]);
    update_option('meiliscout/indexed_meta_keys', ['price']);
    update_option('meiliscout/indexed_term_meta_keys', ['color']);
    $change();

    $result = bulkIndexer(null, runLogger($this), [])->checkStructureChanges();

    expect($result)->toBe(['has_changed' => true, 'changes' => [$key => $expected], 'last_indexed' => '2026-10-01 10:00:00']);
})->with([
    'a post type added' => ['post_types', fn () => update_option('meiliscout/indexed_post_types', ['post', 'page']), ['added' => ['page'], 'removed' => []]],
    'a post type removed' => ['post_types', fn () => update_option('meiliscout/indexed_post_types', []), ['added' => [], 'removed' => ['post']]],
    'a taxonomy added' => ['taxonomies', fn () => update_option('meiliscout/indexed_taxonomies', ['category', 'post_tag']), ['added' => ['post_tag'], 'removed' => []]],
    'a taxonomy removed' => ['taxonomies', fn () => update_option('meiliscout/indexed_taxonomies', []), ['added' => [], 'removed' => ['category']]],
    'a meta key replaced' => ['meta_keys', fn () => update_option('meiliscout/indexed_meta_keys', ['size']), ['added' => ['size'], 'removed' => ['price']]],
    'a term meta key removed' => ['term_meta_keys', fn () => update_option('meiliscout/indexed_term_meta_keys', []), ['added' => [], 'removed' => ['color']]],
    'searchable fields chosen' => ['searchable', fn () => update_option('meiliscout/searchable_attributes', ['post_title']), ['added' => ['post_title'], 'removed' => []]],
    'private posts turned on' => ['statuses', fn () => update_option('meiliscout/index_private', true), ['added' => ['private'], 'removed' => []]],
]);

test('a site indexed before term metas, field order and statuses were recorded has not changed', function () {
    update_option('meiliscout/last_indexing_structure', ['post_types' => ['post'], 'taxonomies' => ['category'], 'meta_keys' => []]);

    expect(bulkIndexer(null, runLogger($this), [])->checkStructureChanges())
        ->toBe(['has_changed' => false, 'changes' => [], 'last_indexed' => null]);
});

test('a site never indexed has everything to add', function () {
    $result = bulkIndexer(null, runLogger($this), [])->checkStructureChanges();

    expect($result['has_changed'])->toBeTrue()
        ->and(array_keys($result['changes']))->toBe(['post_types', 'taxonomies']);
});

test('the log of a run is the logger\'s', function () {
    $logger = $this->createMock(IndexingLogger::class);
    $logger->method('initializeSession')->willReturn('abc');
    $logger->method('getToken')->willReturn('abc');
    $logger->method('getCurrentLog')->willReturn(['status' => 'pending']);
    $logger->expects($this->once())->method('getLogByToken')->with('xyz')->willReturn(['status' => 'completed']);
    $logger->expects($this->once())->method('log')->with('info', 'hello', true);
    $indexer = bulkIndexer(null, $logger, []);

    $indexer->log('info', 'hello', true);

    expect($indexer->initializeLog())->toBe('abc')
        ->and($indexer->getToken())->toBe('abc')
        ->and($indexer->getCurrentLog())->toBe(['status' => 'pending'])
        ->and($indexer->getLogByToken('xyz'))->toBe(['status' => 'completed']);
});

test('a new indexer takes the indexables and the post indexer the site filtered in', function () {
    $indexable = new Manuals;
    $posts = new BatchRecordingPostIndexer;
    $GLOBALS['filters']['meiliscout/indexables'] = [$indexable];
    $GLOBALS['filters']['meiliscout/post_single_indexer'] = $posts;
    wpStub('wp_upload_dir', ['basedir' => sys_get_temp_dir()]);

    $indexer = new Indexer;

    expect((new \ReflectionProperty($indexer, 'indexables'))->getValue($indexer))->toBe([$indexable])
        ->and((new \ReflectionProperty($indexer, 'postSingleIndexer'))->getValue($indexer))->toBe($posts)
        ->and((new \ReflectionProperty($indexer, 'client'))->getValue($indexer))->toBeNull();
});

test('forgetting the index cache makes the next run ask Meilisearch again', function () {
    $client = fakeEngine($this, $calls);
    $indexer = bulkIndexer($client, runLogger($this), [new PlainPosts]);
    inject($indexer, 'indexExistsCache', [POSTS_INDEX => true]);

    $indexer->clearIndexCache();
    $indexer->index();

    expect(callsOf($calls, 'create'))->toHaveCount(1);
});
