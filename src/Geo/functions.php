<?php

declare(strict_types=1);

use Pollora\MeiliScout\Geo\GeoSources;

if (! function_exists('meiliscout_register_geo')) {
    /**
     * Declares where the posts of a type keep their place, for the meiliscout_geo query var.
     *
     * ```php
     * meiliscout_register_geo('agency', 'location');                               // ACF Google Map, Meta Box map
     * meiliscout_register_geo('shop', ['lat' => 'latitude', 'lng' => 'longitude']); // two keys
     * ```
     *
     * The posts index gets `_geo` at the next full indexation.
     *
     * @param  string|array{lat: string, lng: string}  $source  A meta key holding both coordinates, or the keys of each
     */
    function meiliscout_register_geo(string $postType, string|array $source): void
    {
        GeoSources::declare($postType, $source);
    }
}
