<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Services;

use WP_Post;

/**
 * Whether the site keeps a post of an indexed type and status in the posts index.
 */
final class PostInclusion
{
    public static function allows(WP_Post $post): bool
    {
        /**
         * Filters whether a post is indexed, once its type and status are: false
         * leaves it out of the posts index, and of the queries Meilisearch serves.
         * A post left out after being indexed is removed when it is saved again,
         * and by the next full indexation (rebuilt or updated in place).
         *
         * @param  bool  $index  Default true.
         * @param  WP_Post  $post
         */
        return (bool) apply_filters('meiliscout/post/should_index', true, $post);
    }

    /**
     * The posts of these ids the site keeps in the index.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function filter(array $ids): array
    {
        _prime_post_caches($ids, false, false);

        return array_values(array_filter($ids, static function (int $id): bool {
            $post = get_post($id);

            return $post instanceof WP_Post && self::allows($post);
        }));
    }
}
