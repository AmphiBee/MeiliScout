<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Providers;

use Pollora\MeiliScout\Config\RealtimeIndexing;
use Pollora\MeiliScout\Providers\SingleIndexingServiceProvider;

use function Pollora\MeiliScout\Tests\Unit\Services\aTerm;
use function Pollora\MeiliScout\Tests\Unit\Services\freshIndexingState;
use function Pollora\MeiliScout\Tests\Unit\Services\restoreIndexingState;

require_once dirname(__DIR__).'/Services/indexingDoubles.php';

/** The provider as a site with the asynchronous queue registers it: what a hook asks for is readable in the queue. */
function queuingProvider(): SingleIndexingServiceProvider
{
    RealtimeIndexing::save(RealtimeIndexing::ASYNC);
    $provider = new SingleIndexingServiceProvider;
    $provider->register();

    return $provider;
}

/** @return list<string> */
function queued(): array
{
    return array_values(array_map(
        static fn (array $task): string => "{$task['type']} {$task['action']} {$task['id']}",
        get_option('meiliscout/async_queue', [])
    ));
}

/** @return array<string, list<string>> hook => "method@priority" */
function registeredHooks(string $mode): array
{
    RealtimeIndexing::save($mode);
    (new SingleIndexingServiceProvider)->register();

    return array_map(
        static fn (array $hooks): array => array_map(static fn (array $hook): string => "{$hook['callback'][1]}@{$hook['priority']}", $hooks),
        $GLOBALS['actions']
    );
}

const CONTENT_HOOKS = [
    'save_post' => ['handlePostSave@10'],
    'add_attachment' => ['handlePostReindex@10'],
    'edit_attachment' => ['handlePostReindex@10'],
    'delete_post' => ['handlePostDelete@10'],
    'transition_post_status' => ['handlePostStatusChange@10'],
    'updated_post_meta' => ['handlePostMetaUpdate@10'],
    'added_post_meta' => ['handlePostMetaUpdate@10'],
    'deleted_post_meta' => ['handlePostMetaUpdate@10'],
    'meiliscout/reindex_post' => ['handlePostReindex@10'],
    'set_object_terms' => ['handleObjectTermsSet@10'],
    'deleted_term_relationships' => ['handleObjectTermsRemoved@10'],
    'created_term' => ['handleTermCreate@10'],
    'edit_terms' => ['rememberTermBeforeEdit@10'],
    'edited_term' => ['handleTermSave@100'],
    'edited_term_taxonomy' => ['handleTermCountUpdate@10'],
    'edited_term_taxonomies' => ['handleTermsReparented@10'],
    'pre_delete_term' => ['rememberAncestorsBeforeDelete@10'],
    'delete_term' => ['handleTermDelete@10'],
    'updated_term_meta' => ['handleTermMetaUpdate@10'],
    'added_term_meta' => ['handleTermMetaUpdate@10'],
    'deleted_term_meta' => ['handleTermMetaUpdate@10'],
];

beforeEach(function () {
    freshIndexingState();
    update_option('meiliscout/indexed_taxonomies', ['category']);
});

afterEach(fn () => restoreIndexingState());

it('watches every content change, and the queue\'s cron event when asynchronous', function () {
    expect(registeredHooks(RealtimeIndexing::ASYNC))->toBe(['meiliscout_process_async_queue' => ['process@10'], ...CONTENT_HOOKS]);
});

it('watches content only, without a cron processor, when sending at the end of the request', function () {
    expect(registeredHooks(RealtimeIndexing::SHUTDOWN))->toBe(CONTENT_HOOKS);
});

it('watches no content when real-time indexing is off, but still sends what was queued', function () {
    expect(registeredHooks(RealtimeIndexing::OFF))->toBe(['meiliscout_process_async_queue' => ['process@10']]);
});

it('leaves the cron event to a processor another provider registered', function () {
    $GLOBALS['filters']['meiliscout/register_async_queue_processor'] = false;

    expect(registeredHooks(RealtimeIndexing::OFF))->toBe([]);
});

it('does nothing while indexing is skipped', function (\Closure $change) {
    $provider = queuingProvider();
    $GLOBALS['filters']['meiliscout/skip_indexing'] = true;
    $GLOBALS['posts'][7] = new \WP_Post(7);
    $GLOBALS['terms'][3] = $GLOBALS['tax_terms'][] = aTerm(3);

    $change($provider);

    expect(queued())->toBe([]);
})->with([
    'a save' => [fn (SingleIndexingServiceProvider $provider) => $provider->handlePostSave(7, new \WP_Post(7), true)],
    'a deletion' => [fn (SingleIndexingServiceProvider $provider) => $provider->handlePostDelete(7)],
    'a status change' => [fn (SingleIndexingServiceProvider $provider) => $provider->handlePostStatusChange('publish', 'draft', new \WP_Post(7))],
    'a reindex request' => [fn (SingleIndexingServiceProvider $provider) => $provider->handlePostReindex(7)],
    'a new term' => [fn (SingleIndexingServiceProvider $provider) => $provider->handleTermCreate(3, 1003, 'category')],
    'an edited term' => [fn (SingleIndexingServiceProvider $provider) => $provider->handleTermSave(3, 1003, 'category')],
    'a term count' => [fn (SingleIndexingServiceProvider $provider) => $provider->handleTermCountUpdate(1003, 'category')],
    'reparented terms' => [fn (SingleIndexingServiceProvider $provider) => $provider->handleTermsReparented([1003])],
    'a deleted term' => [fn (SingleIndexingServiceProvider $provider) => $provider->handleTermDelete(3, 1003, 'category', aTerm(3))],
    'a term meta' => [fn (SingleIndexingServiceProvider $provider) => $provider->handleTermMetaUpdate(1, 3, 'color', 'red')],
]);

it('queues a saved post, but no revision and no auto-draft', function () {
    $provider = queuingProvider();
    $GLOBALS['revisions'][8] = 7;

    $provider->handlePostSave(7, new \WP_Post(7), true);
    $provider->handlePostSave(8, new \WP_Post(8), true);
    $provider->handlePostSave(9, new \WP_Post(9, 'post', '', 'auto-draft'), false);
    $provider->handlePostStatusChange('auto-draft', 'new', new \WP_Post(10, 'post', '', 'auto-draft'));
    $provider->handlePostReindex(404);

    expect(queued())->toBe(['post index 7']);
});

it('keeps the title of a deleted post for the activity log', function (string $title, array $extra) {
    $provider = queuingProvider();
    $GLOBALS['posts'][7] = new \WP_Post(7, 'post', $title);

    $provider->handlePostDelete(7);

    expect(get_option('meiliscout/async_queue')['post:7'])->toBe(['type' => 'post', 'action' => 'remove', 'id' => 7, 'extra' => $extra]);
})->with([
    'titled' => ['Hello', ['label' => 'Hello']],
    'untitled' => ['', []],
]);

it('queues the attachments of a post whose status changed, when media are indexed', function () {
    update_option('meiliscout/indexed_post_types', ['post', 'attachment']);
    wpStub('get_children', ['21', '22']);
    $provider = queuingProvider();

    $provider->handlePostStatusChange('private', 'publish', new \WP_Post(7));

    expect(queued())->toBe(['post index 7', 'post index 21', 'post index 22'])
        ->and(wpCalls('get_children'))->toBe([[['post_parent' => 7, 'post_type' => 'attachment', 'fields' => 'ids', 'post_status' => 'any']]]);
});

it('looks for no attachment when there is nothing to carry over', function (array $types, string $new, string $old, string $type) {
    update_option('meiliscout/indexed_post_types', $types);
    $provider = queuingProvider();

    $provider->handlePostStatusChange($new, $old, new \WP_Post(7, $type));

    expect(wpCalls('get_children'))->toBe([]);
})->with([
    'same status' => [['post', 'attachment'], 'publish', 'publish', 'post'],
    'media not indexed' => [['post'], 'private', 'publish', 'post'],
    'itself an attachment' => [['attachment'], 'private', 'inherit', 'attachment'],
]);

it('re-indexes a post whose terms really changed', function (array $now, array $before, array $expected) {
    $provider = queuingProvider();
    $GLOBALS['posts'][7] = new \WP_Post(7);
    wpStub('is_object_in_taxonomy', true);

    $provider->handleObjectTermsSet(7, [], $now, 'category', false, $before);

    expect(queued())->toBe($expected)
        ->and(wpCalls('is_object_in_taxonomy'))->toBe($expected === [] ? [] : [['post', 'category']]);
})->with([
    'a term added' => [['1', 2], [1], ['post index 7']],
    'the same terms in another order' => [['2', '1'], [1, 2], []],
]);

it('re-indexes a post that lost terms, but not an object of another kind', function (bool $isPost, bool $inTaxonomy, array $expected) {
    $provider = queuingProvider();
    if ($isPost) {
        $GLOBALS['posts'][7] = new \WP_Post(7);
    }
    wpStub('is_object_in_taxonomy', $inTaxonomy);

    $provider->handleObjectTermsRemoved(7, [1], 'category');

    expect(queued())->toBe($expected);
})->with([
    'a post' => [true, true, ['post index 7']],
    'a taxonomy of users' => [true, false, []],
    'no post under this id' => [false, true, []],
]);

it('indexes a new term alone', function () {
    queuingProvider()->handleTermCreate(3, 1003, 'category');

    expect(queued())->toBe(['term index 3']);
});

it('re-indexes the former and new ancestors of a moved term, and its posts', function () {
    $provider = queuingProvider();
    $GLOBALS['terms'][3] = aTerm(3, parent: 10);
    $provider->rememberTermBeforeEdit(3, 'category');
    $GLOBALS['terms'][3] = aTerm(3, parent: 20);
    $GLOBALS['ancestors'] = [10 => [11], 3 => [20, 21, 0]];

    $provider->handleTermSave(3, 1003, 'category');

    expect(queued())->toBe(['term index 3', 'term index 10', 'term index 11', 'term index 20', 'term index 21', 'posts_for_term reindex 3'])
        ->and(get_option('meiliscout/async_queue')['posts_for_term:3']['extra'])->toBe(['taxonomy' => 'category']);
});

it('re-indexes a renamed term and its posts, not its ancestors', function () {
    $provider = queuingProvider();
    $GLOBALS['terms'][3] = aTerm(3, name: 'Old', parent: 10);
    $provider->rememberTermBeforeEdit(3, 'category');
    $GLOBALS['terms'][3] = aTerm(3, name: 'New', parent: 10);
    $GLOBALS['ancestors'] = [3 => [10]];

    $provider->handleTermSave(3, 1003, 'category');

    expect(queued())->toBe(['term index 3', 'posts_for_term reindex 3']);
});

it('re-indexes a term whose post count changed, with its ancestors', function () {
    $provider = queuingProvider();
    $GLOBALS['tax_terms'][] = aTerm(3);
    $GLOBALS['ancestors'] = [3 => [2, 1]];

    $provider->handleTermCountUpdate(1003, 'category');

    expect(queued())->toBe(['term index 3', 'term index 2', 'term index 1']);
});

it('ignores the count of a term that is not indexed or not found', function (int $ttId, string $taxonomy) {
    $provider = queuingProvider();
    $GLOBALS['tax_terms'] = [aTerm(3), aTerm(4, 'post_tag')];

    $provider->handleTermCountUpdate($ttId, $taxonomy);

    expect(queued())->toBe([]);
})->with([
    'taxonomy not indexed' => [1004, 'post_tag'],
    'unknown term' => [9999, 'category'],
]);

it('removes a deleted term and re-indexes the ancestors it had, once', function () {
    $provider = queuingProvider();
    $GLOBALS['ancestors'] = [3 => ['2', '1']];
    $provider->rememberAncestorsBeforeDelete(3, 'category');
    $GLOBALS['ancestors'] = [];

    $provider->handleTermDelete(3, 1003, 'category', aTerm(3, name: 'News'));

    expect(queued())->toBe(['term remove 3', 'term index 2', 'term index 1'])
        ->and(get_option('meiliscout/async_queue')['term:3']['extra'])->toBe(['label' => 'News']);

    update_option('meiliscout/async_queue', []);
    $provider->handleTermDelete(3, 1003, 'category', aTerm(3));

    expect(queued())->toBe(['term remove 3']);
});

it('re-indexes a term whose meta changed, when the term exists', function () {
    $provider = queuingProvider();
    $GLOBALS['terms'][3] = aTerm(3);

    $provider->handleTermMetaUpdate(1, 3, 'color', 'red');
    $provider->handleTermMetaUpdate(2, 404, 'color', 'red');

    expect(queued())->toBe(['term index 3']);
});
