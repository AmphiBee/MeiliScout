<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Commands;

use Pollora\MeiliScout\Commands\IndexCommand;
use Pollora\MeiliScout\Embedders\Embedders;

use function Pollora\MeiliScout\Tests\Unit\Admin\contentDb;

use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetLogger;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshLogs;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\restoreDb;

require_once dirname(__DIR__).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    Embedders::reset();
    $this->logs = freshLogs();
    $this->db = contentDb();
});

afterEach(function () {
    forgetLogger($this->logs);
    restoreDb();
    Embedders::reset();
    leaveSite();
});

function accepted(): array
{
    return [202, ['taskUid' => 1, 'indexUid' => 'x', 'status' => 'enqueued', 'type' => 'indexDeletion', 'enqueuedAt' => '2026-01-01T00:00:00Z']];
}

/**
 * @return list<string>
 */
function told(string $method): array
{
    return array_column(wpCalls("WP_CLI::{$method}"), 0);
}

it('purges both indexes, and indexes nothing', function () {
    $meili = (new FakeMeili(['DELETE /indexes/example_test_posts' => accepted(), 'DELETE /indexes/example_test_taxonomies' => accepted()]))->install();

    (new IndexCommand)([], ['purge' => true]);

    expect(array_column($meili->requests, 'path'))->toBe(['/indexes/example_test_posts', '/indexes/example_test_taxonomies'])
        ->and(told('success'))->toBe(['Purge completed successfully!']);
});

it('reports a command that fails as an error', function (string $method, array $options) {
    $call = fn () => (new IndexCommand)->{$method}([], $options);

    expect($call)->toThrow(\RuntimeException::class, 'Error: ');
})->with([
    'purge' => ['__invoke', ['purge' => true]],
    'chunk' => ['index_chunk', ['offset' => 0, 'limit' => 10]],
]);

it('says which indexes searches read and which are written, and what is left to do', function () {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 1;
    $GLOBALS['wp_options']['meiliscout/legacy_indexes'] = ['posts'];

    (new IndexCommand)->status([], []);
    [$format, $rows, $columns] = wpCalls('WP_CLI\Utils\format_items')[0];

    expect($format)->toBe('table')
        ->and(array_column($rows, 'index'))->toBe(['posts', 'taxonomies'])
        ->and($rows[0]['writes go to'])->toBe('example_test_posts')
        ->and($rows[0]['format'])->toStartWith('1 (current: ')
        ->and(told('warning')[0])->toStartWith('Migration pending')
        ->and(told('log'))->toBe(['Searches no longer read posts: delete them with `wp meiliscout delete-legacy-indexes`.']);
});

it('warns once per index whose embedding tasks failed', function () {
    $GLOBALS['filters']['meiliscout/embedders'] = ['posts' => ['a' => ['source' => 'userProvided', 'dimensions' => 3], 'b' => ['source' => 'userProvided', 'dimensions' => 3]]];
    (new FakeMeili([
        'GET /indexes/example_test_posts/stats' => ['numberOfDocuments' => 10, 'numberOfEmbeddedDocuments' => 7],
        'GET /tasks/' => ['results' => [['uid' => 9, 'status' => 'failed', 'error' => ['message' => 'quota'], 'enqueuedAt' => '2026-01-02T00:00:00Z', 'finishedAt' => '2026-01-02T00:00:00Z']], 'total' => 2, 'limit' => 1, 'from' => 9, 'next' => null],
    ]))->install();

    (new IndexCommand)->status([], []);
    $rows = wpCalls('WP_CLI\Utils\format_items')[1][1];

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['without vector'])->toBe(3)
        ->and(told('warning'))->toHaveCount(1)
        ->and(told('warning')[0])->toStartWith('example_test_posts has ');
});

it('deletes the legacy indexes and names them', function (array $legacy, string $message) {
    $meili = (new FakeMeili(['DELETE /indexes/posts' => accepted(), 'DELETE /indexes/terms' => accepted()]))->install();
    $GLOBALS['wp_options']['meiliscout/legacy_indexes'] = $legacy;

    (new IndexCommand)->delete_legacy_indexes([], []);

    expect(told('success'))->toBe([$message])
        ->and($meili->requests)->toHaveCount(count($legacy));
})->with(['two' => [['posts', 'terms'], 'Deleted: posts, terms'], 'none' => [[], 'No legacy index to delete.']]);

it('needs both bounds of a chunk', function (array $options) {
    (new FakeMeili)->install();

    expect(fn () => (new IndexCommand)->index_chunk([], $options))->toThrow(\RuntimeException::class, 'Both --offset and --limit are required');
})->with(['no limit' => [['offset' => 0]], 'no offset' => [['limit' => 10]]]);

it('indexes in processes of their own, clearing with the first only, then moves the searches', function () {
    (new FakeMeili)->install();
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 1;
    $this->db->postCount = 25;
    wpStub('WP_CLI::runcommand', (object) ['return_code' => 0, 'stderr' => '']);

    (new IndexCommand)([], ['chunk-size' => '10', 'clear' => true]);

    expect(array_column(wpCalls('WP_CLI::runcommand'), 0))->toBe([
        'meiliscout index-chunk --offset=0 --limit=10 --clear',
        'meiliscout index-chunk --offset=10 --limit=10',
        'meiliscout index-chunk --offset=20 --limit=10',
    ])
        ->and(wpCalls('WP_CLI::runcommand')[0][1])->toBe(['launch' => true, 'exit_error' => false, 'return' => 'all'])
        ->and($GLOBALS['wp_options']['meiliscout/schema_version'])->toBeGreaterThan(1)
        ->and(told('success'))->toContain('All chunks completed successfully!');
});

it('stops at the first chunk that fails, without moving the searches', function () {
    (new FakeMeili)->install();
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 1;
    $this->db->postCount = 25;
    wpStub('WP_CLI::runcommand', (object) ['return_code' => 1, 'stderr' => 'out of memory']);

    expect(fn () => (new IndexCommand)([], ['chunk-size' => 10]))->toThrow(\RuntimeException::class, 'Chunk 1 failed: out of memory')
        ->and(wpCalls('WP_CLI::runcommand'))->toHaveCount(1)
        ->and($GLOBALS['wp_options']['meiliscout/schema_version'])->toBe(1);
});

it('warns of the taxonomies this request does not register', function () {
    (new FakeMeili)->install();
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['ghost'];
    wpStub('taxonomy_exists', false);
    wpStub('WP_CLI::runcommand', (object) ['return_code' => 0, 'stderr' => '']);

    (new IndexCommand)([], ['chunk-size' => 10, 'clear' => true]);

    expect(told('warning'))->toBe(['Not registered on this request, left out of the taxonomies index: ghost.']);
});
