<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Query\Builders;

use Pollora\MeiliScout\Contracts\QueryInterface;
use Pollora\MeiliScout\Geo\GeoArea;
use Pollora\MeiliScout\Geo\GeoSources;
use Pollora\MeiliScout\Query\UnsupportedQuery;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\IndexSettings;

/**
 * meiliscout_geo: only the posts with a place in the area. Runs after
 * FieldsBuilder: the places come back with the ids, to measure distances.
 */
final class GeoBuilder implements QueryBuilderInterface
{
    /**
     * @param  array<string, mixed>  $searchParams
     *
     * @throws UnsupportedQuery When the var is no area, or the index has no places yet
     */
    public function build(QueryInterface $query, array &$searchParams): void
    {
        $area = GeoArea::of($query);

        if (! $area instanceof GeoArea) {
            return;
        }

        // Pushed with the settings of an index whose post types have a place (meiliscout_register_geo())
        $sortable = IndexSettings::sortable(IndexNames::active('posts'));
        if ($sortable !== null && ! in_array(GeoSources::FIELD, $sortable, true)) {
            throw new UnsupportedQuery('geo_not_indexed');
        }

        $searchParams['filter'][] = $area->filter();

        if (isset($searchParams['attributesToRetrieve']) && is_array($searchParams['attributesToRetrieve'])) {
            $searchParams['attributesToRetrieve'][] = GeoSources::FIELD;
        }
    }
}
