<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Geo;

/**
 * The post types whose posts have a place, and where they keep it
 * (meiliscout_register_geo()). Their documents get `_geo`, which the
 * meiliscout_geo query var filters and sorts on.
 */
final class GeoSources
{
    /**
     * The document field holding a post's place, as Meilisearch names it.
     */
    public const string FIELD = '_geo';

    /**
     * @var array<string, GeoSource>
     */
    private static array $declared = [];

    /**
     * Declares where the posts of a type keep their place; a later declaration for the type replaces it.
     *
     * @param  string|array{lat?: mixed, lng?: mixed}  $source
     *
     * @throws \InvalidArgumentException
     */
    public static function declare(string $postType, string|array $source): void
    {
        self::$declared[$postType] = GeoSource::of($postType, $source);
    }

    /**
     * Every source, by post type.
     *
     * @return array<string, GeoSource>
     */
    public static function all(): array
    {
        /**
         * Filters the post types whose posts have a place.
         *
         * @param  array<string, GeoSource>  $sources  By post type
         */
        $sources = apply_filters('meiliscout/geo_sources', self::$declared);

        return array_filter(is_array($sources) ? $sources : [], static fn (mixed $source): bool => $source instanceof GeoSource);
    }

    public static function forPostType(string $postType): ?GeoSource
    {
        return self::all()[$postType] ?? null;
    }

    /**
     * Whether some post type has a place: the posts index then has `_geo`.
     */
    public static function any(): bool
    {
        return self::all() !== [];
    }

    /**
     * Forgets the declarations (tests).
     */
    public static function reset(): void
    {
        self::$declared = [];
    }
}
