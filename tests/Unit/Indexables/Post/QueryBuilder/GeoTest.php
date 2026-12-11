<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Indexables\Post\QueryBuilder;

use Pollora\MeiliScout\Query\MeiliQueryBuilder;
use Pollora\MeiliScout\Query\UnsupportedQuery;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\IndexSettings;

beforeEach(function () {
    $GLOBALS['wp_options'] = [];
});

/**
 * @param  array<string, mixed>  $vars
 * @return array<string, mixed>
 */
function geoParams(array $vars): array
{
    return (new MeiliQueryBuilder)->build(new MockWPQuery(['post_type' => 'agency', 'meiliscout_geo' => ['lat' => 43.2927, 'lng' => 5.5701, 'radius' => 50000], ...$vars]));
}

test('the area is a filter next to the others', function () {
    expect(geoParams([])['filter'])->toBe("post_type = 'agency' AND post_status = 'publish' AND _geoRadius(43.2927, 5.5701, 50000)");
});

test('ordering by distance puts the nearest first, whatever order says', function () {
    expect(geoParams(['orderby' => 'distance'])['sort'])->toBe(['_geoPoint(43.2927, 5.5701):asc'])
        ->and(geoParams(['orderby' => 'distance', 'order' => 'DESC'])['sort'])->toBe(['_geoPoint(43.2927, 5.5701):asc'])
        ->and(geoParams(['orderby' => 'distance title', 'order' => 'ASC'])['sort'])->toBe(['_geoPoint(43.2927, 5.5701):asc', 'post_title_sort:asc']);
});

test('an orderby array may put the farthest first', function () {
    expect(geoParams(['orderby' => ['distance' => 'DESC', 'title' => 'ASC']])['sort'])->toBe(['_geoPoint(43.2927, 5.5701):desc', 'post_title_sort:asc']);
});

test('without meiliscout_geo, distance is no order Meilisearch knows', function () {
    expect((new MeiliQueryBuilder)->build(new MockWPQuery(['orderby' => 'distance']))['sort'])->toBe(['post_date:desc']);
});

test('the places come back with the ids, to measure distances', function () {
    expect(geoParams([])['attributesToRetrieve'])->toBe(['ID', '_geo']);
});

test('an index pushed without places leaves the query to the fallback', function () {
    IndexSettings::remember(IndexNames::active('posts'), ['sortableAttributes' => ['post_date']]);
    expect(fn () => geoParams([]))->toThrow(UnsupportedQuery::class, 'geo_not_indexed');

    IndexSettings::remember(IndexNames::active('posts'), ['sortableAttributes' => ['post_date', '_geo']]);
    expect(geoParams([])['filter'])->toContain('_geoRadius');
});
