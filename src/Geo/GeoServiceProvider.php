<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Geo;

use Pollora\MeiliScout\Foundation\ServiceProvider;

/**
 * Posts with a place: meiliscout_register_geo(), and no post for the geo queries Meilisearch does not answer.
 */
final class GeoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        require_once __DIR__.'/functions.php';

        new UnservedGeoQuery;
    }
}
