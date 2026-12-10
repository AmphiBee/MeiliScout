<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Pollora\MeiliScout\Documents\ItemSync;
use Pollora\MeiliScout\Services\ActivityLog;
use Pollora\MeiliScout\Services\AsyncIndexingQueue;
use Pollora\MeiliScout\Services\IndexingTask;
use Pollora\MeiliScout\Services\MeilisearchUnavailableException;
use Pollora\MeiliScout\Services\PostSingleIndexer;
use Pollora\MeiliScout\Services\TaxonomySingleIndexer;

require_once __DIR__.'/indexingDoubles.php';

const ASYNC_QUEUE = 'meiliscout/async_queue';

/** Posts asked of it, each with the queue as it was then; id 13 fails. */
final class QueueWatchingPostIndexer extends PostSingleIndexer
{
    /** @var list<array{string, mixed}> */
    public array $operations = [];

    public function __construct() {}

    public function indexPost(int|\WP_Post $post): bool
    {
        if ($post === 13) {
            throw new \RuntimeException('Meilisearch is down');
        }

        $this->operations[] = ["index {$post}", get_option(ASYNC_QUEUE, 'empty')];

        return true;
    }

    public function removePost(int $postId): bool
    {
        $this->operations[] = ["remove {$postId}", get_option(ASYNC_QUEUE, 'empty')];

        return false;
    }

    public function reindexPostsForTerm(int $termId, string $taxonomy): int
    {
        $this->operations[] = ["reindex {$taxonomy} {$termId}", get_option(ASYNC_QUEUE, 'empty')];

        return 4;
    }
}

final class QueueWatchingTermIndexer extends TaxonomySingleIndexer
{
    /** @var list<string> */
    public array $operations = [];

    public function __construct() {}

    public function indexTerm(int|\WP_Term $term): bool
    {
        $this->operations[] = "index {$term}";

        return true;
    }

    public function removeTerm(int $termId): bool
    {
        $this->operations[] = "remove {$termId}";

        return true;
    }
}

beforeEach(fn () => freshIndexingState());
afterEach(fn () => restoreIndexingState());

it('keeps one task per item, the last one, and schedules one run in five minutes', function () {
    $queue = new AsyncIndexingQueue;
    $before = time();

    $queue->enqueue('post', 'index', 7);
    $queue->enqueue('term', 'index', 7);
    $queue->enqueue('post', 'remove', 7, ['label' => 'Hello']);

    expect(get_option(ASYNC_QUEUE))->toBe([
        'post:7' => ['type' => 'post', 'action' => 'remove', 'id' => 7, 'extra' => ['label' => 'Hello']],
        'term:7' => ['type' => 'term', 'action' => 'index', 'id' => 7, 'extra' => []],
    ])
        ->and($GLOBALS['cron'])->toHaveCount(1)
        ->and($GLOBALS['cron'][0]['hook'])->toBe('meiliscout_process_async_queue')
        ->and($GLOBALS['cron'][0]['timestamp'])->toBeBetween($before + 300, time() + 300);
});

it('waits as long as the filter says', function () {
    $GLOBALS['filters']['meiliscout/async_indexing_delay'] = '30';

    expect((new AsyncIndexingQueue)->getDelay())->toBe(30);
});

it('starts a new queue when the stored one is not a list', function () {
    update_option(ASYNC_QUEUE, 'corrupted');

    (new AsyncIndexingQueue)->enqueue('post', 'index', 7);

    expect(array_keys(get_option(ASYNC_QUEUE)))->toBe(['post:7']);
});

it('empties the queue before running it, runs each task, and a failure stops nothing', function () {
    $posts = new QueueWatchingPostIndexer;
    $terms = new QueueWatchingTermIndexer;
    $queue = new AsyncIndexingQueue($posts, $terms);
    $queue->enqueue('post', 'index', 13);
    $queue->enqueue('post', 'index', 7);
    $queue->enqueue('term', 'remove', 3);

    $queue->process();

    expect($posts->operations)->toBe([['index 7', 'empty']])
        ->and($terms->operations)->toBe(['remove 3'])
        ->and(array_map(static fn (array $entry): string => "{$entry['operation']} {$entry['status']}", ActivityLog::all()))
        ->toBe(['term.remove success', 'post.index success', 'post.index error']);
});

it('does nothing with an empty queue', function () {
    $posts = new QueueWatchingPostIndexer;

    (new AsyncIndexingQueue($posts, new QueueWatchingTermIndexer))->process();

    expect($posts->operations)->toBe([])
        ->and(ActivityLog::all())->toBe([]);
});

it('builds its own indexers to run the queue when it was given none', function () {
    $queue = new AsyncIndexingQueue;
    $queue->enqueue('unknown', 'index', 1);

    $queue->process();

    expect(get_option(ASYNC_QUEUE, 'empty'))->toBe('empty')
        ->and(ActivityLog::all()[0]['operation'])->toBe('unknown.index');
});

it('sends each task to the indexer and method it names', function (array $task, array $posts, array $terms) {
    $postIndexer = new QueueWatchingPostIndexer;
    $termIndexer = new QueueWatchingTermIndexer;

    (new IndexingTask($postIndexer, $termIndexer))->run($task);

    expect(array_column($postIndexer->operations, 0))->toBe($posts)
        ->and($termIndexer->operations)->toBe($terms);
})->with([
    'index a post' => [IndexingTask::make('post', 'index', 1), ['index 1'], []],
    'remove a post' => [IndexingTask::make('post', 'remove', 1), ['remove 1'], []],
    'index a term' => [IndexingTask::make('term', 'index', 2), [], ['index 2']],
    'remove a term' => [IndexingTask::make('term', 'remove', 2), [], ['remove 2']],
    'a term\'s posts' => [IndexingTask::make('posts_for_term', 'reindex', 5, ['taxonomy' => 'category']), ['reindex category 5'], []],
    'unknown post action' => [IndexingTask::make('post', 'reindex', 1), [], []],
    'unknown term action' => [IndexingTask::make('term', 'reindex', 1), [], []],
    'unknown action on a term\'s posts' => [IndexingTask::make('posts_for_term', 'index', 1), [], []],
    'unknown type' => [IndexingTask::make('user', 'index', 1), [], []],
]);

it('records what a task did, under the name of the item', function (array $task, string $label, string $status, int $items, ?string $error) {
    $GLOBALS['posts'][1] = new \WP_Post(1, 'post', 'Hello');
    $GLOBALS['terms'][5] = aTerm(5, name: 'News');

    (new IndexingTask(new QueueWatchingPostIndexer, new QueueWatchingTermIndexer))->run($task);
    ActivityLog::flush();

    expect(ActivityLog::all()[0])->toMatchArray(['label' => $label, 'status' => $status, 'items' => $items, 'error' => $error]);
})->with([
    'a post by its title' => [IndexingTask::make('post', 'index', 1), 'Hello', 'success', 1, null],
    'a term by its name' => [IndexingTask::make('term', 'index', 5), 'News', 'success', 1, null],
    'the posts of a term, counted' => [IndexingTask::make('posts_for_term', 'reindex', 5, ['taxonomy' => 'category']), 'News', 'success', 4, null],
    'a gone item by the label kept' => [IndexingTask::make('post', 'index', 99, ['label' => 'Old title']), 'Old title', 'success', 1, null],
    'an unknown item by its id' => [IndexingTask::make('term', 'index', 99), '#99', 'success', 1, null],
    'a refused change' => [IndexingTask::make('post', 'remove', 1), 'Hello', 'error', 1, 'Meilisearch did not accept the change.'],
]);

it('records then throws again what a task throws', function () {
    $tasks = new IndexingTask(new QueueWatchingPostIndexer, new QueueWatchingTermIndexer);

    expect(fn () => $tasks->run(IndexingTask::make('post', 'index', 13)))->toThrow(\RuntimeException::class, 'Meilisearch is down');
    ActivityLog::flush();

    expect(ActivityLog::all()[0])->toMatchArray(['status' => 'error', 'items' => 0, 'error' => 'Meilisearch is down', 'label' => '#13']);
});

it('cannot write another plugin\'s documents without Meilisearch', function () {
    $tasks = new IndexingTask(new QueueWatchingPostIndexer, new QueueWatchingTermIndexer);

    expect(fn () => $tasks->run(IndexingTask::make(ItemSync::TASK_TYPE, ItemSync::SYNC, 0, ['index' => 'manuals'])))
        ->toThrow(MeilisearchUnavailableException::class);
});
