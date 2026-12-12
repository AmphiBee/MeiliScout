<?php

declare(strict_types=1);

use Pollora\MeiliScout\Geo\GeoArea;
use Pollora\MeiliScout\Query\UnsupportedQuery;
use Pollora\MeiliScout\Tests\Unit\Indexables\Post\QueryBuilder\MockWPQuery;

function geoArea(mixed $geo): ?GeoArea
{
    return GeoArea::of(new MockWPQuery(['meiliscout_geo' => $geo]));
}

test('no area is asked for without the var', function () {
    expect(GeoArea::of(new MockWPQuery([])))->toBeNull()
        ->and(geoArea([]))->toBeNull();
});

test('a radius keeps the places within that distance of the point', function () {
    expect(geoArea(['lat' => 43.2927, 'lng' => 5.5701, 'radius' => 50000])->filter())->toBe('_geoRadius(43.2927, 5.5701, 50000)');
});

test('bounds keep the places inside a box, a map\'s visible area', function () {
    expect(geoArea(['bounds' => ['north' => 51.1, 'east' => 9.6, 'south' => 41.3, 'west' => -5.2]])->filter())
        ->toBe('_geoBoundingBox([51.1, 9.6], [41.3, -5.2])');
});

test('a radius and bounds keep the places in both', function () {
    expect(geoArea(['lat' => 43.3, 'lng' => 5.4, 'radius' => 1000, 'bounds' => ['north' => 44, 'east' => 6, 'south' => 43, 'west' => 5]])->filter())
        ->toBe('_geoRadius(43.3, 5.4, 1000) AND _geoBoundingBox([44, 6], [43, 5])');
});

test('a point alone keeps every place, to measure and sort by distance', function () {
    expect(geoArea(['lat' => 43.3, 'lng' => 5.4])->filter())->toBe('_geoBoundingBox([90, 180], [-90, -180])');
});

test('an area that is not one is refused rather than ignored', function (mixed $geo) {
    expect(fn () => geoArea($geo))->toThrow(UnsupportedQuery::class, 'invalid_arg:meiliscout_geo');
})->with([
    'not an array' => ['marseille'],
    'a latitude alone' => [['lat' => 43.3]],
    'out of range' => [['lat' => 91, 'lng' => 5.4]],
    'a radius without a point' => [['radius' => 1000]],
    'a negative radius' => [['lat' => 43.3, 'lng' => 5.4, 'radius' => -5]],
    'bounds with south above north' => [['bounds' => ['north' => 41, 'east' => 6, 'south' => 44, 'west' => 5]]],
    'incomplete bounds' => [['bounds' => ['north' => 44, 'east' => 6]]],
    'nothing to look for' => [['zoom' => 12]],
]);

test('sorting by distance needs a point', function () {
    $bounds = ['bounds' => ['north' => 44, 'east' => 6, 'south' => 43, 'west' => 5]];

    expect(geoArea(['lat' => 43.3, 'lng' => 5.4])->sortAttribute())->toBe('_geoPoint(43.3, 5.4)')
        ->and(fn () => geoArea($bounds)->sortAttribute())->toThrow(UnsupportedQuery::class)
        ->and(fn () => GeoArea::of(new MockWPQuery(['meiliscout_geo' => $bounds, 'orderby' => 'distance'])))
        ->toThrow(UnsupportedQuery::class, 'invalid_arg:meiliscout_geo');
});

test('query vars ask for an area when they hold a value of the var', function () {
    expect(GeoArea::askedBy([]))->toBeFalse()
        ->and(GeoArea::askedBy(['meiliscout_geo' => '']))->toBeFalse()
        ->and(GeoArea::askedBy(['meiliscout_geo' => []]))->toBeFalse()
        ->and(GeoArea::askedBy(['meiliscout_geo' => 'marseille']))->toBeTrue()
        ->and(GeoArea::askedBy(['meiliscout_geo' => ['lat' => 43.3, 'lng' => 5.4]]))->toBeTrue();
});

test('a query orders by distance when its orderby names it', function (mixed $orderby, bool $expected) {
    expect(GeoArea::ordersByDistance(new MockWPQuery(['orderby' => $orderby])))->toBe($expected);
})->with([
    'alone' => ['distance', true],
    'among others' => ['distance title', true],
    'in an array' => [['distance' => 'DESC', 'title' => 'ASC'], true],
    'not' => ['title', false],
]);
