<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Geo;

use WP_Post;

/**
 * How far the posts of a geo query are from its point, in metres: in
 * `$query->meiliscout['distances']` (by post id) and on each post (`$post->distance`).
 */
final class GeoDistances
{
    /**
     * Meilisearch's distance from the point it sorted by.
     */
    private const string SORT_DISTANCE = '_geoDistance';

    /**
     * The distances of Meilisearch's hits from the area's point.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return array<int, int> By post id
     */
    public static function ofHits(array $hits, GeoArea $area): array
    {
        if (! $area->origin instanceof GeoPoint) {
            return [];
        }

        $distances = [];

        foreach ($hits as $hit) {
            $place = $hit[GeoSources::FIELD] ?? null;
            $point = is_array($place) ? GeoPoint::of($place['lat'] ?? null, $place['lng'] ?? null) : null;

            $distance = match (true) {
                is_numeric($hit[self::SORT_DISTANCE] ?? null) => (float) $hit[self::SORT_DISTANCE],
                $point instanceof GeoPoint => $area->origin->distanceTo($point),
                default => null,
            };

            if ($distance !== null && isset($hit['ID'])) {
                $distances[(int) $hit['ID']] = (int) round($distance);
            }
        }

        return $distances;
    }

    /**
     * The posts, each with its distance: a copy, so that the post cached by
     * WordPress does not keep the distance of this query.
     *
     * @param  array<int, mixed>  $posts
     * @param  array<int, int>  $distances  By post id
     * @return array<int, mixed>
     */
    public static function attach(array $posts, array $distances): array
    {
        if ($distances === []) {
            return $posts;
        }

        return array_map(static function (mixed $post) use ($distances): mixed {
            if (! $post instanceof WP_Post || ! isset($distances[$post->ID])) {
                return $post;
            }

            $post = clone $post;
            // WP_Post allows dynamic properties, as WordPress's own `filter` and plugins' fields
            // @phpstan-ignore property.notFound
            $post->distance = $distances[$post->ID];

            return $post;
        }, $posts);
    }
}
