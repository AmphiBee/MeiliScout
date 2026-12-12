<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Geo;

use WP_Query;

/**
 * The geo queries Meilisearch did not answer (down, `geo_not_indexed`, an
 * argument that is no area, `use_meilisearch => false`) return no post: MySQL
 * knows no distance, and would ignore meiliscout_geo and return every post.
 */
final class UnservedGeoQuery
{
    public const string REASON_KEY = 'geo_unserved';

    private const string NOT_SERVED = 'not_served';

    public function __construct()
    {
        // After QueryIntegration (same priority, hooked later): only what it left
        add_filter('posts_pre_query', [$this, 'answer'], PHP_INT_MAX, 2);
        add_filter('found_posts_query', [$this, 'skipFoundRowsQuery'], PHP_INT_MAX, 2);
        add_filter('found_posts', [$this, 'foundPosts'], PHP_INT_MIN, 2);
    }

    /**
     * @param  array<int, mixed>|null  $posts  Null unless Meilisearch or another plugin answered
     * @return array<int, mixed>|null
     */
    public function answer($posts, WP_Query $query): ?array
    {
        if ($posts !== null || ! GeoArea::askedBy($query->query_vars)) {
            return $posts;
        }

        $meiliscout = isset($query->meiliscout) && is_array($query->meiliscout) ? $query->meiliscout : [];
        $query->meiliscout = [self::REASON_KEY => $meiliscout['reason'] ?? self::NOT_SERVED, 'distances' => []] + $meiliscout;
        $query->found_posts = 0;
        $query->max_num_pages = 0;

        return [];
    }

    /**
     * No SELECT FOUND_ROWS() after a geo query answered here.
     */
    public function skipFoundRowsQuery(string $sql, WP_Query $query): string
    {
        return self::isUnserved($query) ? '' : $sql;
    }

    public function foundPosts(int|string $found, WP_Query $query): int|string
    {
        return self::isUnserved($query) ? 0 : $found;
    }

    private static function isUnserved(WP_Query $query): bool
    {
        return isset($query->meiliscout[self::REASON_KEY]);
    }
}
