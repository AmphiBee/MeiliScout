<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\MeilisearchUnavailableException;
use Pollora\MeiliScout\Services\PostSingleIndexer;

require_once __DIR__.'/indexingDoubles.php';

const POSTS = 'example_test_posts';

function postIndexerOn(?Client $client, ?PlainPosts $indexable = null): PostSingleIndexer
{
    $indexer = new PostSingleIndexer;
    inject($indexer, 'client', $client);
    inject($indexer, 'indexable', $indexable ?? new PlainPosts);

    return $indexer;
}

/** The messages an indexer logged, as "type: message". */
function logged(PostSingleIndexer $indexer): array
{
    return array_map(static fn (array $entry): string => "{$entry['type']}: {$entry['message']}", $indexer->getOperationLog()['operations']);
}

beforeEach(function () {
    freshIndexingState();
    update_option('meiliscout/indexed_post_types', ['post']);
});

afterEach(fn () => restoreIndexingState());

test('a published post of an indexed type is written to a new index with its settings', function () {
    $indexer = postIndexerOn(fakeEngine($this, $calls));
    $GLOBALS['posts'][7] = new \WP_Post(7, 'post', 'Hello');

    expect($indexer->indexPost(7))->toBeTrue()
        ->and($calls)->toBe([
            ['create', POSTS, ['primaryKey' => 'ID']],
            ['settings', POSTS, ['filterableAttributes' => ['post_status']]],
            ['add', POSTS, [['ID' => 7, 'post_title' => 'Hello']]],
        ])
        ->and(logged($indexer))->toBe(["success: Item 'Hello' (ID: 7) indexed successfully"]);
});

test('settings an existing index already has are not sent again', function () {
    $client = fakeEngine($this, $calls, existing: [POSTS]);
    $indexer = postIndexerOn($client);

    $indexer->indexPost(new \WP_Post(7));
    $indexer->indexPost(new \WP_Post(8));

    expect(array_column($calls, 0))->toBe(['settings', 'add', 'add']);
});

test('a post that left the indexable statuses is removed from the index', function (string $status) {
    $indexer = postIndexerOn(fakeEngine($this, $calls, existing: [POSTS]));

    expect($indexer->indexPost(new \WP_Post(7, 'post', 'Hello', $status)))->toBeTrue()
        ->and($calls)->toBe([['delete', POSTS, 7]]);
})->with(['draft', 'trash', 'private']);

test('a post of a type that is not indexed is left alone', function () {
    $indexer = postIndexerOn(fakeEngine($this, $calls));

    expect($indexer->indexPost(new \WP_Post(7, 'page')))->toBeTrue()
        ->and($calls)->toBe([])
        ->and(logged($indexer))->toBe(["info: Post type 'page' is not configured for indexing"]);
});

test('an unknown post id is an error', function () {
    $indexer = postIndexerOn(fakeEngine($this, $calls));

    expect($indexer->indexPost(404))->toBeFalse()
        ->and($indexer->lastError())->toBe('Post with ID 404 not found')
        ->and($calls)->toBe([]);
});

test('a write Meilisearch refuses is logged and thrown', function () {
    $client = fakeEngine($this, $calls, existing: [POSTS], failures: ['addDocuments' => new \RuntimeException('refused')]);
    $indexer = postIndexerOn($client);

    expect(fn () => $indexer->indexPost(new \WP_Post(7)))->toThrow(\RuntimeException::class, 'refused');
    expect($indexer->lastError())->toBe('Failed to index item: refused');
});

test('without Meilisearch, indexing throws and removing reports a failure', function () {
    $indexer = postIndexerOn(null);

    expect(fn () => $indexer->indexPost(new \WP_Post(7)))->toThrow(MeilisearchUnavailableException::class);
    expect($indexer->removePost(7))->toBeFalse()
        ->and($indexer->lastError())->toStartWith('Failed to remove item 7: Meilisearch is not reachable');
});

test('an index that cannot be checked stops the write', function () {
    $indexer = postIndexerOn(fakeEngine($this, $calls, failures: ['getIndex' => meiliError(500)]));

    expect(fn () => $indexer->indexPost(new \WP_Post(7)))->toThrow(ApiException::class);
    expect($calls)->toBe([])
        ->and(logged($indexer)[0])->toBe("error: Failed to ensure index '".POSTS."' exists: HTTP 500");
});

test('while a migration is pending, writes and removals are repeated on the index searches read', function () {
    update_option('meiliscout/last_indexing_structure', []);
    $indexer = postIndexerOn(fakeEngine($this, $calls, existing: [POSTS, 'posts']));

    $indexer->indexPost(new \WP_Post(7));
    $indexer->removePost(8);

    expect(array_column(callsOf($calls, 'add'), 0))->toBe([POSTS, 'posts'])
        ->and(callsOf($calls, 'delete'))->toBe([[POSTS, 8], ['posts', 8]]);
});

test('a legacy index that was deleted is not written to again', function () {
    update_option('meiliscout/last_indexing_structure', []);
    $indexer = postIndexerOn(fakeEngine($this, $calls, existing: [POSTS]));

    $indexer->removePost(8);

    expect($calls)->toBe([['delete', POSTS, 8]]);
});

test('a failure on the index searches still read does not fail the write', function () {
    update_option('meiliscout/last_indexing_structure', []);
    $client = fakeEngine($this, $calls, existing: [POSTS, 'posts'], failures: ['deleteDocument:posts' => new \RuntimeException('gone')]);
    $indexer = postIndexerOn($client);

    expect($indexer->removePost(8))->toBeTrue()
        ->and(logged($indexer))->toContain('error: Failed to update the index searches still read (posts): gone');
});

test('a batch sends the indexable posts in one request and counts the others', function () {
    $indexable = new PlainPosts(unreadable: [2]);
    $indexer = postIndexerOn(fakeEngine($this, $calls), null);
    $GLOBALS['posts'][3] = new \WP_Post(3, 'post', 'Three');

    $statistics = $indexer->indexPosts([
        new \WP_Post(1, 'post', 'One'),
        new \WP_Post(2),
        3,
        new \WP_Post(4, 'post', '', 'draft'),
        new \WP_Post(5, 'page'),
        999,
    ], $indexable);

    expect($statistics)->toBe(['indexed' => 2, 'skipped' => 2, 'errors' => 2])
        ->and($indexable->preloaded)->toBe([[1, 2, 3]])
        ->and(callsOf($calls, 'add'))->toBe([[POSTS, [['ID' => 1, 'post_title' => 'One'], ['ID' => 3, 'post_title' => 'Three']]]])
        ->and(logged($indexer))->toContain('error: Failed to format post 2: unreadable meta');
});

test('a batch with nothing to index asks nothing of Meilisearch', function (array $posts, array $expected) {
    $indexer = postIndexerOn(null);

    expect($indexer->indexPosts($posts, null))->toBe($expected);
})->with([
    'no post' => [[], ['indexed' => 0, 'skipped' => 0, 'errors' => 0]],
    'only drafts' => [[new \WP_Post(1, 'post', '', 'draft')], ['indexed' => 0, 'skipped' => 1, 'errors' => 0]],
]);

test('a batch Meilisearch refuses counts every post of it as an error', function () {
    $client = fakeEngine($this, $calls, failures: ['addDocuments' => new \RuntimeException('refused')]);
    $indexer = postIndexerOn($client);

    expect($indexer->indexPosts([new \WP_Post(1), new \WP_Post(2)], null))->toBe(['indexed' => 0, 'skipped' => 0, 'errors' => 2])
        ->and($indexer->lastError())->toBe('Batch indexing failed: refused');
});

test('the index is checked once for all the batches of a run', function () {
    $client = fakeEngine($this, $calls, existing: [POSTS]);
    $indexer = postIndexerOn($client);

    $indexer->indexPosts([new \WP_Post(1)], null);
    update_option('meiliscout/index_settings_hash/'.POSTS, 'stale');
    $indexer->indexPosts([new \WP_Post(2)], null);

    expect(array_column($calls, 0))->toBe(['settings', 'add', 'add']);
});

test('the posts of a term are indexed again, page by page', function () {
    $pages = [
        array_map(static fn (int $id) => new \WP_Post($id), range(1, 100)),
        [new \WP_Post(101)],
    ];
    wpStub('get_posts', fn (array $args) => $pages[$args['paged'] - 1] ?? []);
    $indexer = postIndexerOn(fakeEngine($this, $calls, existing: [POSTS]));

    expect($indexer->reindexPostsForTerm(5, 'category'))->toBe(101)
        ->and(array_map(static fn (array $call): int => $call[0]['paged'], wpCalls('get_posts')))->toBe([1, 2])
        ->and(wpCalls('get_posts')[0][0])->toMatchArray([
            'post_type' => ['post'],
            'posts_per_page' => 100,
            'post_status' => ['publish'],
            'no_found_rows' => true,
            'tax_query' => [['taxonomy' => 'category', 'field' => 'term_id', 'terms' => 5]],
        ])
        ->and(logged($indexer))->toContain('success: Re-indexed 101 posts for term 5 in taxonomy category');
});

test('a failure while indexing a term\'s posts is reported with the count reached', function () {
    wpStub('get_posts', [new \WP_Post(1), new \WP_Post(2)]);
    $failing = new class extends PlainPosts
    {
        public function formatForIndexing(mixed $item): array
        {
            return $item->ID === 2 ? throw new \RuntimeException('broken') : ['ID' => $item->ID];
        }
    };
    $indexer = postIndexerOn(fakeEngine($this, $calls, existing: [POSTS]), $failing);

    expect($indexer->reindexPostsForTerm(5, 'category'))->toBe(1)
        ->and($indexer->lastError())->toBe('Failed to re-index posts for term 5: broken');
});

test('the indexable is the one a plugin substituted for posts, if any', function () {
    $substitute = new PlainPosts;
    $GLOBALS['filters']['meiliscout/indexables'] = [new PlainTerms, $substitute];
    $indexer = new PostSingleIndexer;
    inject($indexer, 'client', fakeEngine($this, $calls));

    $indexer->indexPost(new \WP_Post(7, 'post', 'Hello'));

    expect(callsOf($calls, 'add'))->toBe([[POSTS, [['ID' => 7, 'post_title' => 'Hello']]]]);
});

test('without a substitute, the plugin\'s own indexable is used', function () {
    $GLOBALS['filters']['meiliscout/indexables'] = [new PlainTerms];
    $indexer = new PostSingleIndexer;
    inject($indexer, 'client', fakeEngine($this, $calls));

    $indexer->removePost(7);

    expect($calls)->toBe([['delete', IndexNames::name('posts'), 7]]);
});

test('the operation log keeps the last fifty entries, saved every ten and on request', function () {
    $indexer = postIndexerOn(fakeEngine($this, $calls));
    $saved = static fn (): array => get_option('meiliscout/post_single_indexer_log', ['operations' => []])['operations'];

    foreach (range(1, 9) as $id) {
        $indexer->indexPost(new \WP_Post($id, 'page'));
    }
    expect($saved())->toBe([]);

    $indexer->indexPost(new \WP_Post(10, 'page'));
    expect($saved())->toHaveCount(10);

    foreach (range(11, 63) as $id) {
        $indexer->indexPost(new \WP_Post($id, 'page'));
    }
    $indexer->flushLogs();

    expect($saved())->toHaveCount(50);
});

test('flushing saves what is pending, and clearing empties the saved log', function () {
    $indexer = postIndexerOn(null);

    $indexer->indexPost(new \WP_Post(1, 'page'));
    $indexer->flushLogs();
    expect(get_option('meiliscout/post_single_indexer_log')['operations'])->toHaveCount(1);

    $indexer->clearOperationLog();
    expect(get_option('meiliscout/post_single_indexer_log')['operations'])->toBe([]);
});

test('an error is saved at once and can be forgotten', function () {
    $indexer = postIndexerOn(null);

    $indexer->indexPost(404);
    expect(get_option('meiliscout/post_single_indexer_log')['operations'])->toHaveCount(1);

    $indexer->clearLastError();
    expect($indexer->lastError())->toBeNull();
});

test('an item the generic entry point does not accept is not written', function () {
    $indexer = postIndexerOn(fakeEngine($this, $calls));
    $GLOBALS['posts'][5] = new \WP_Post(5, 'page', 'About');

    expect($indexer->indexItem(5))->toBeTrue()
        ->and($indexer->indexItem(404))->toBeTrue()
        ->and($calls)->toBe([])
        ->and(logged($indexer))->toBe([
            "info: Item 'About' is not configured for indexing",
            "info: Item 'Post ID: 404' is not configured for indexing",
        ]);
});
