<?php

declare(strict_types=1);

use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Exceptions\ApiException;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\OrphanDocuments;
use Pollora\MeiliScout\Services\PostSingleIndexer;

/*
 * meiliscout/post/should_index leaves some posts of an indexed type out of
 * the index: never written, removed when saved again once left out, and by
 * a full indexation updating the index in place.
 */

const SHOULD_INDEX_ITEST_CHILD = 'Should index child';

// Only the child this test creates: the index is shared with the other tests
function shouldIndexItestLeaveOutChildren(bool $index, WP_Post $post): bool
{
    return $index && $post->post_title !== SHOULD_INDEX_ITEST_CHILD;
}

function shouldIndexItestWait(): void
{
    $client = ClientFactory::getClient();

    for ($attempt = 0; $attempt < 100 && $client->getTasks((new TasksQuery)->setStatuses(['enqueued', 'processing'])->setLimit(1))->getTotal() > 0; $attempt++) {
        usleep(100_000);
    }
}

function shouldIndexItestIndexed(int $id): bool
{
    try {
        ClientFactory::getClient()->index(IndexNames::active('posts'))->getDocument($id);

        return true;
    } catch (ApiException) {
        return false;
    }
}

beforeEach(function () {
    $this->parent = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Should index parent']);
    $this->child = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => SHOULD_INDEX_ITEST_CHILD, 'post_parent' => $this->parent]);
});

afterEach(function () {
    remove_filter('meiliscout/post/should_index', 'shouldIndexItestLeaveOutChildren');

    foreach ([$this->child, $this->parent] as $id) {
        wp_delete_post($id, true);
        (new PostSingleIndexer)->removePost($id);
    }

    shouldIndexItestWait();
});

test('a post the site leaves out is not indexed, the others are', function () {
    add_filter('meiliscout/post/should_index', 'shouldIndexItestLeaveOutChildren', 10, 2);
    $indexer = new PostSingleIndexer;
    $indexer->indexPost($this->parent);
    $indexer->indexPost($this->child);
    shouldIndexItestWait();

    expect(shouldIndexItestIndexed($this->parent))->toBeTrue()
        ->and(shouldIndexItestIndexed($this->child))->toBeFalse();
})->group('integration');

test('a post left out once indexed is removed when indexed again', function () {
    (new PostSingleIndexer)->indexPost($this->child);
    shouldIndexItestWait();
    expect(shouldIndexItestIndexed($this->child))->toBeTrue();

    add_filter('meiliscout/post/should_index', 'shouldIndexItestLeaveOutChildren', 10, 2);
    (new PostSingleIndexer)->indexPost($this->child);
    shouldIndexItestWait();

    expect(shouldIndexItestIndexed($this->child))->toBeFalse();
})->group('integration');

test('a batch skips the posts left out', function () {
    add_filter('meiliscout/post/should_index', 'shouldIndexItestLeaveOutChildren', 10, 2);
    $stats = (new PostSingleIndexer)->indexPosts([$this->parent, $this->child], null);
    shouldIndexItestWait();

    expect($stats)->toMatchArray(['indexed' => 1, 'skipped' => 1])
        ->and(shouldIndexItestIndexed($this->child))->toBeFalse();
})->group('integration');

test('a full indexation in place removes the posts left out since they were indexed', function () {
    (new PostSingleIndexer)->indexPosts([$this->parent, $this->child], null);
    shouldIndexItestWait();
    expect(shouldIndexItestIndexed($this->child))->toBeTrue();

    add_filter('meiliscout/post/should_index', 'shouldIndexItestLeaveOutChildren', 10, 2);
    (new OrphanDocuments(ClientFactory::getClient()))->delete(new PostIndexable, IndexNames::active('posts'));
    shouldIndexItestWait();

    expect(shouldIndexItestIndexed($this->parent))->toBeTrue()
        ->and(shouldIndexItestIndexed($this->child))->toBeFalse();
})->group('integration');
