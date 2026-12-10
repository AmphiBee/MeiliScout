<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Admin;

use Pollora\MeiliScout\Admin\Rest\IndexationController;
use Pollora\MeiliScout\Services\ActivityLog;
use Pollora\MeiliScout\Services\IndexingLogger;

require_once __DIR__.'/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    ActivityLog::reset();
    $GLOBALS['cron'] = [];
    $this->logs = freshLogs();
    $this->db = contentDb();
    wpStub('_get_cron_array', []);
});

afterEach(function () {
    forgetLogger($this->logs);
    restoreDb();
    ActivityLog::reset();
    $GLOBALS['cron'] = [];
    leaveSite();
});

/**
 * A log as a run leaves it.
 */
function runLog(array $progress = [], string $status = 'pending', array $entries = []): IndexingLogger
{
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();
    foreach ($entries as [$type, $message]) {
        $logger->log($type, $message);
    }
    $logger->progress($progress);
    if ($status !== 'pending') {
        $logger->complete($status);
    }

    return $logger;
}

/**
 * Dates the log's last write back, as a run that died.
 */
function ageLog(int $seconds): void
{
    $file = (string) $GLOBALS['transients']['meiliscout_indexing_log_path'];
    $log = json_decode((string) file_get_contents($file), true);
    $log['end_time'] = gmdate('Y-m-d H:i:s', time() - $seconds);
    file_put_contents($file, json_encode($log));
}

function entry(string $id, string $kind, string $status, ?array $task = null): array
{
    return ['id' => $id, 'kind' => $kind, 'status' => $status, 'task' => $task];
}

it('is idle without a log, waiting once WP-Cron has the run', function (array $cron, string $status) {
    wpStub('_get_cron_array', $cron);

    expect(IndexationController::currentRun())->toBe(['status' => $status]);
})->with([
    'nothing planned' => [[100 => ['other_hook' => []]], 'idle'],
    'planned' => [[100 => ['meiliscout_process_indexation' => []]], 'waiting'],
]);

it('shows how many posts and terms an indexation sends, and where it is', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['category'];
    $this->db->postCount = 42;
    $this->db->termCount = 7;

    expect((new IndexationController)->show()->get_data())->toBe(['totals' => ['posts' => 42, 'terms' => 7], 'run' => ['status' => 'idle']]);
});

it('reads the status of a run from its log', function (array $progress, string $logged, int $age, string $status) {
    runLog($progress, $logged);
    if ($age > 0) {
        ageLog($age);
    }

    expect(IndexationController::currentRun()['status'])->toBe($status);
})->with([
    'not started' => [['indexes' => []], 'pending', 0, 'waiting'],
    'running' => [['indexes' => ['posts' => ['done' => 1]]], 'pending', 0, 'running'],
    'quiet for a while' => [['indexes' => ['posts' => ['done' => 1]]], 'pending', 200, 'running'],
    'dead' => [['indexes' => ['posts' => ['done' => 1]]], 'pending', 400, 'stalled'],
    'completed' => [[], 'completed', 0, 'completed'],
    'error' => [[], 'error', 0, 'error'],
]);

it('lists the indexes of a run, its last lines and its last error', function () {
    $entries = [['error', 'first'], ...array_map(fn (int $i) => ['info', "line {$i}"], range(1, 8)), ['error', 'last']];
    runLog(['mode' => 'rebuild', 'indexes' => ['posts' => ['done' => 3, 'total' => 9], 2024 => ['done' => 0]]], 'pending', $entries);

    $run = IndexationController::currentRun();

    expect($run['mode'])->toBe('rebuild')
        ->and($run['indexes'])->toBe([['name' => 'posts', 'done' => 3, 'total' => 9], ['name' => '2024', 'done' => 0]])
        ->and($run['error'])->toBe('last')
        ->and($run['entries'])->toHaveCount(8)
        ->and($run['entries'][7]['message'])->toBe('last')
        ->and($run['ended_at'])->toBeNull()
        ->and($run['started_at'])->toBeString();
});

it('says when a finished run ended', function () {
    runLog([], 'completed');

    expect(IndexationController::currentRun()['ended_at'])->toBeString()
        ->and(IndexationController::currentRun()['error'])->toBeNull();
});

it('schedules a run on WP-Cron and wakes it', function (?string $mode, bool $rebuild) {
    (new FakeMeili)->install();

    $data = (new IndexationController)->start(new \WP_REST_Request(['mode' => $mode]))->get_data();

    expect($GLOBALS['cron'])->toHaveCount(1)
        ->and($GLOBALS['cron'][0]['hook'])->toBe('meiliscout_process_indexation')
        ->and($GLOBALS['cron'][0]['args'])->toBe([['clear_indices' => $rebuild, 'index_posts' => true, 'index_taxonomies' => true]])
        ->and(wpCalls('spawn_cron'))->toHaveCount(1)
        ->and($data['status'])->toBe('waiting')
        ->and($data['mode'])->toBe($rebuild ? 'rebuild' : 'update')
        ->and($data['entries'][0]['message'])->toBe('Indexation will start soon...');
})->with(['rebuild' => ['rebuild', true], 'update' => ['update', false], 'by default' => [null, false]]);

it('starts no second run while one is going', function () {
    (new FakeMeili)->install();
    runLog(['indexes' => ['posts' => []]]);

    $response = (new IndexationController)->start(new \WP_REST_Request([]));

    expect($response->get_error_code())->toBe('meiliscout_indexation_running')
        ->and($response->get_error_data())->toBe(['status' => 409])
        ->and(wpCalls('wp_schedule_single_event'))->toBe([]);
});

it('does not start or read the backlog without Meilisearch', function () {
    foreach ([(new IndexationController)->start(new \WP_REST_Request([])), (new IndexationController)->backlog()] as $response) {
        expect($response->get_error_code())->toBe('meiliscout_unreachable')
            ->and($response->get_error_data())->toBe(['status' => 503]);
    }

    expect(wpCalls('wp_schedule_single_event'))->toBe([]);
});

it('says when the backlog cannot be read', function () {
    (new FakeMeili(['GET /tasks/' => [500, ['message' => 'tasks are gone', 'code' => 'internal', 'type' => 'internal', 'link' => '']]]))->install();

    $response = (new IndexationController)->backlog();

    expect($response->get_error_code())->toBe('meiliscout_backlog_unknown')
        ->and($response->get_error_data())->toBe(['status' => 502])
        ->and($response->get_error_message())->toContain('tasks are gone');
});

it('lists the activity without the tasks, saying which can run again', function () {
    $GLOBALS['wp_options']['meiliscout/activity'] = [entry('a', 'post', 'error', ['type' => 'post']), entry('b', 'term', 'success')];

    expect((new IndexationController)->activity(new \WP_REST_Request([]))->get_data())->toBe([
        ['id' => 'a', 'kind' => 'post', 'status' => 'error', 'retryable' => true],
        ['id' => 'b', 'kind' => 'term', 'status' => 'success', 'retryable' => false],
    ]);
});

it('filters the activity by kind and status, up to a limit', function (array $params, array $ids) {
    $GLOBALS['wp_options']['meiliscout/activity'] = [entry('a', 'post', 'error'), entry('b', 'term', 'success'), entry('c', 'post', 'success')];

    expect(array_column((new IndexationController)->activity(new \WP_REST_Request($params))->get_data(), 'id'))->toBe($ids);
})->with([
    'a kind' => [['kind' => 'post'], ['a', 'c']],
    'a status' => [['status' => 'success'], ['b', 'c']],
    'both' => [['kind' => 'post', 'status' => 'success'], ['c']],
    'empty filters' => [['kind' => '', 'status' => ''], ['a', 'b', 'c']],
    'a limit' => [['limit' => 2], ['a', 'b']],
    'at least one' => [['limit' => -3], ['a']],
]);

it('runs a failed task again, once', function () {
    (new FakeMeili)->install();
    $task = ['type' => 'unknown', 'action' => 'index', 'id' => 5, 'extra' => ['label' => 'A post']];
    $GLOBALS['wp_options']['meiliscout/activity'] = [entry('abc', 'post', 'error', $task)];

    $data = (new IndexationController)->retry(new \WP_REST_Request(['id' => 'abc']))->get_data();
    $again = (new IndexationController)->retry(new \WP_REST_Request(['id' => 'abc']));

    expect($data['label'])->toBe('A post')
        ->and($data)->not->toHaveKey('task')
        ->and(ActivityLog::all())->toHaveCount(2)
        ->and(ActivityLog::all()[1]['retried'])->toBeTrue()
        ->and($again->get_error_code())->toBe('meiliscout_not_retryable')
        ->and($again->get_error_data())->toBe(['status' => 404]);
});

it('records a task that fails again instead of failing the request', function () {
    (new FakeMeili)->install();
    $GLOBALS['wp_options']['meiliscout/activity'] = [entry('abc', 'post', 'error', ['type' => 'post', 'action' => 'index', 'id' => 5, 'extra' => []])];
    wpStub('get_post', function () {
        static $calls = 0;
        if ($calls++ > 0) {
            throw new \RuntimeException('database gone');
        }

        return null;
    });

    $data = (new IndexationController)->retry(new \WP_REST_Request(['id' => 'abc']))->get_data();

    expect($data['status'])->toBe('error')
        ->and($data['error'])->toBe('database gone')
        ->and($data['retryable'])->toBeTrue();
});

it('keeps the task to run it later when Meilisearch is unreachable', function () {
    $GLOBALS['wp_options']['meiliscout/activity'] = [entry('abc', 'post', 'error', ['type' => 'post'])];

    $response = (new IndexationController)->retry(new \WP_REST_Request(['id' => 'abc']));

    expect($response->get_error_code())->toBe('meiliscout_unreachable')
        ->and(ActivityLog::all()[0]['task'])->toBe(['type' => 'post']);
});

it('deletes the indexes searches left behind', function () {
    $meili = (new FakeMeili(['DELETE /indexes/posts' => [202, ['taskUid' => 1]]]))->install();
    $GLOBALS['wp_options']['meiliscout/legacy_indexes'] = ['posts'];

    expect((new IndexationController)->deleteLegacyIndexes()->get_data())->toBe(['deleted' => ['posts']])
        ->and($meili->sent('DELETE', '/indexes/posts'))->toHaveCount(1);
});

it('says why they could not be deleted', function () {
    $GLOBALS['wp_options']['meiliscout/legacy_indexes'] = ['posts'];

    $response = (new IndexationController)->deleteLegacyIndexes();

    expect($response->get_error_code())->toBe('meiliscout_delete_failed')
        ->and($response->get_error_data())->toBe(['status' => 502]);
});

it('deletes nothing while searches still read the previous indexes', function () {
    $meili = (new FakeMeili)->install();
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 1;
    $GLOBALS['wp_options']['meiliscout/legacy_indexes'] = ['posts'];

    $response = (new IndexationController)->deleteLegacyIndexes();

    expect($response->get_error_code())->toBe('meiliscout_migration_pending')
        ->and($response->get_error_data())->toBe(['status' => 409])
        ->and($meili->requests)->toBe([]);
});
