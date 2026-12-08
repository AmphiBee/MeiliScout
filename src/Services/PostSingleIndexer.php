<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Services;

use Exception;

use function get_post;
use function get_posts;
use function in_array;

use Pollora\MeiliScout\Config\Settings;
use Pollora\MeiliScout\Contracts\Indexable;
use Pollora\MeiliScout\Indexables\PostIndexable;
use WP_Post;

/**
 * Service for managing single post indexing operations in Meilisearch.
 *
 * This service handles real-time indexing of individual WordPress posts
 * when they are created, updated, or deleted. It extends the abstract
 * single indexer to provide post-specific functionality.
 *
 * @since 1.0.0
 */
class PostSingleIndexer extends AbstractSingleIndexer
{
    /**
     * Number of posts loaded per query when re-indexing a term's posts.
     */
    private const int TERM_REINDEX_BATCH_SIZE = 100;

    /**
     * Ensures the index exists, but only checks once per session.
     */
    private bool $indexChecked = false;

    /**
     * Indexes or updates a single post in Meilisearch.
     *
     * This method extends the parent indexItem method to handle post-specific
     * logic, including automatic removal of posts that should no longer be indexed.
     *
     * @param  int|WP_Post  $post  The post ID or WP_Post object to index
     * @return bool True if the post was successfully processed, false otherwise
     *
     * @throws Exception If there's an error during the indexing process
     */
    public function indexPost(int|WP_Post $post): bool
    {
        $postObject = $this->normalizePost($post);

        if (! $postObject instanceof WP_Post) {
            $id = $post instanceof WP_Post ? $post->ID : $post;
            $this->logOperation('error', "Post with ID {$id} not found");

            return false;
        }

        // If post should not be indexed (wrong type or status), remove it from index
        if (! $this->shouldIndex($postObject)) {
            if (! $this->shouldIndexPostType($postObject->post_type)) {
                $this->logOperation('info', "Post type '{$postObject->post_type}' is not configured for indexing");

                return true; // Not an error
            }

            // A status that is not indexed, or a post the site leaves out: removed if it was indexed
            return $this->removePost($postObject->ID);
        }

        return $this->indexItem($postObject);
    }

    /**
     * Removes a post from the Meilisearch index.
     *
     * This method provides a post-specific interface for removing posts
     * from the search index.
     *
     * @param  int  $postId  The ID of the post to remove
     * @return bool True if the post was successfully removed, false otherwise
     */
    public function removePost(int $postId): bool
    {
        return $this->removeItem($postId);
    }

    /**
     * Re-indexes all posts that are associated with a specific taxonomy term.
     *
     * This method is useful when a taxonomy term is updated, as it ensures
     * that all posts using that term have their search index updated with
     * the new term information.
     *
     * @param  int  $termId  The ID of the term whose associated posts should be re-indexed
     * @param  string  $taxonomy  The taxonomy of the term
     * @return int The number of posts that were re-indexed
     */
    public function reindexPostsForTerm(int $termId, string $taxonomy): int
    {
        $reindexedCount = 0;

        try {
            // Walk the term's posts page by page: loading them all at once
            // primes the meta of every post in a single object-cache write,
            // which a widely used term turns into a Redis OOM.
            ObjectCacheIsolation::run(function () use ($termId, $taxonomy, &$reindexedCount): void {
                $page = 1;

                do {
                    $posts = get_posts([
                        'post_type' => $this->getIndexedPostTypes(),
                        'posts_per_page' => self::TERM_REINDEX_BATCH_SIZE,
                        'paged' => $page,
                        'orderby' => 'ID',
                        'order' => 'ASC',
                        'no_found_rows' => true,
                        'post_status' => PostIndexable::indexableStatuses(),
                        'tax_query' => [
                            [
                                'taxonomy' => $taxonomy,
                                'field' => 'term_id',
                                'terms' => $termId,
                            ],
                        ],
                    ]);

                    foreach ($posts as $post) {
                        if ($this->indexPost($post)) {
                            $reindexedCount++;
                        }
                    }

                    if (function_exists('wp_cache_flush_runtime')) {
                        wp_cache_flush_runtime();
                    }

                    $page++;
                } while (count($posts) === self::TERM_REINDEX_BATCH_SIZE);
            });

            $this->logOperation('success', "Re-indexed {$reindexedCount} posts for term {$termId} in taxonomy {$taxonomy}");

        } catch (Exception $exception) {
            $this->logOperation('error', "Failed to re-index posts for term {$termId}: ".$exception->getMessage());
        }

        return $reindexedCount;
    }

    /**
     * Indexes multiple posts in batch with optimized performance.
     *
     * This method uses bulk preloading and sends all documents to Meilisearch
     * in a single API call for maximum efficiency.
     *
     * @param  WP_Post[]|int[]  $posts  Array of post objects or post IDs
     * @return array{indexed: int, skipped: int, errors: int} Statistics about the batch operation
     */
    public function indexPosts(array $posts, ?Indexable $indexable): array
    {
        if ($indexable instanceof Indexable) {
            $this->indexable = $indexable;
        }

        $statistics = [
            'indexed' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        if ($posts === []) {
            return $statistics;
        }

        // Normalize all posts first
        $normalizedPosts = [];
        $postsToIndex = [];

        foreach ($posts as $post) {
            $postObject = $this->normalizePost($post);
            if (! $postObject instanceof WP_Post) {
                $statistics['errors']++;

                continue;
            }

            $normalizedPosts[] = $postObject;

            // Check if should be indexed
            if ($this->shouldIndex($postObject)) {
                $postsToIndex[] = $postObject;
            } else {
                $statistics['skipped']++;
            }
        }

        if ($postsToIndex === []) {
            return $statistics;
        }

        try {
            // Ensure index exists once for the entire batch
            $this->ensureIndexExistsOnce();

            // Get the indexable
            /** @var PostIndexable $indexable */
            $indexable = $this->indexable();
            $indexable->preloadBatchData($postsToIndex);

            // Format all documents, each followed by the documents it brings along
            $documents = [];
            $formattedIds = [];
            foreach ($postsToIndex as $post) {
                try {
                    $document = $indexable->formatForIndexing($post);
                    $documents = [...$documents, ...$this->withDependentDocuments($document, $post)];
                    $formattedIds[] = $post->ID;
                } catch (Exception $e) {
                    $statistics['errors']++;
                    $this->logOperation('error', "Failed to format post {$post->ID}: ".$e->getMessage());
                }
            }

            // Send the documents in bounded requests, then drop the dependent documents no longer brought along
            if ($documents !== []) {
                $index = $this->client()->index($indexable->getIndexName());
                $this->writeWithDependentDocuments($index, $documents, $formattedIds);
                $statistics['indexed'] = count($formattedIds);
            }

            // Aggressive memory cleanup after batch
            unset($documents, $formattedIds, $postsToIndex);
            gc_collect_cycles();

        } catch (Exception $exception) {
            $statistics['errors'] += count($postsToIndex) - $statistics['indexed'];
            $this->logOperation('error', 'Batch indexing failed: '.$exception->getMessage());
        }

        return $statistics;
    }

    /**
     * Creates the PostIndexable instance for formatting post data.
     *
     * @return Indexable The post indexable instance
     */
    protected function createIndexable(): Indexable
    {
        return $this->resolveIndexable(new PostIndexable);
    }

    /**
     * Gets the WordPress option key for storing post indexing operation logs.
     *
     * @return string The option key for post operation logs
     */
    protected function getLogOptionKey(): string
    {
        return 'meiliscout/post_single_indexer_log';
    }

    /**
     * Checks if a post should be indexed based on plugin configuration.
     *
     * This method verifies that the post type is configured for indexing
     * and that the post status allows for indexing.
     *
     * @param  mixed  $item  The post to check (WP_Post object or post ID)
     * @return bool True if the post should be indexed, false otherwise
     */
    protected function shouldIndex(mixed $item): bool
    {
        $post = $this->normalizePost($item);

        if (! $post instanceof WP_Post) {
            return false;
        }

        // Check if post type should be indexed
        if (! $this->shouldIndexPostType($post->post_type)) {
            return false;
        }

        // Check if post status allows indexing
        return $this->shouldIndexPostStatus($post->post_status) && $this->isIncluded($post);
    }

    /**
     * Gets the unique identifier for a post.
     *
     * @param  mixed  $item  The post (WP_Post object or post ID)
     * @return int|string The post ID
     */
    protected function getItemId(mixed $item): int|string
    {
        $post = $this->normalizePost($item);

        return $post instanceof WP_Post ? $post->ID : (int) $item;
    }

    /**
     * Gets a human-readable name for a post for logging purposes.
     *
     * @param  mixed  $item  The post (WP_Post object or post ID)
     * @return string The post title or a default description
     */
    protected function getItemName(mixed $item): string
    {
        $post = $this->normalizePost($item);

        return $post instanceof WP_Post ? $post->post_title : "Post ID: {$item}";
    }

    /**
     * Normalizes input to a WP_Post object.
     *
     * @param  int|WP_Post  $post  The post ID or WP_Post object
     * @return WP_Post|null The WP_Post object or null if not found
     */
    private function normalizePost(int|WP_Post $post): ?WP_Post
    {
        if ($post instanceof WP_Post) {
            return $post;
        }

        $postObject = get_post($post);

        return $postObject instanceof WP_Post ? $postObject : null;
    }

    /**
     * Checks if a post type should be indexed based on plugin settings.
     *
     * @param  string  $postType  The post type to check
     * @return bool True if the post type should be indexed, false otherwise
     */
    private function shouldIndexPostType(string $postType): bool
    {
        $indexedPostTypes = Settings::get('indexed_post_types', []);

        return in_array($postType, $indexedPostTypes, true);
    }

    /**
     * Checks if a post status allows indexing.
     *
     * Only certain post statuses are indexed (typically 'publish').
     * This can be extended through WordPress filters.
     *
     * @param  string  $postStatus  The post status to check
     * @return bool True if posts with this status should be indexed, false otherwise
     */
    private function shouldIndexPostStatus(string $postStatus): bool
    {
        $indexableStatuses = PostIndexable::indexableStatuses();

        return in_array($postStatus, $indexableStatuses, true);
    }

    /**
     * Whether the site keeps a post of an indexed type and status in the index.
     */
    private function isIncluded(WP_Post $post): bool
    {
        /**
         * Filters whether a post is indexed, once its type and status are: false
         * leaves it out of the posts index, and of the queries Meilisearch serves.
         * A post left out after being indexed is removed when it is saved again,
         * and by the next full indexation.
         *
         * @param  bool  $index  Default true.
         * @param  WP_Post  $post
         */
        return (bool) apply_filters('meiliscout/post/should_index', true, $post);
    }

    /**
     * Gets the list of post types that are configured for indexing.
     *
     * @return string[] Array of indexed post types
     */
    private function getIndexedPostTypes(): array
    {
        return Settings::get('indexed_post_types', []);
    }

    private function ensureIndexExistsOnce(): void
    {
        if ($this->indexChecked) {
            return;
        }

        $this->ensureIndexExists();
        $this->indexChecked = true;
    }
}
