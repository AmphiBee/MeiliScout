<?php

declare(strict_types=1);

use Pollora\MeiliScout\Geo\GeoPoint;

test('a point needs a latitude and a longitude in range', function (mixed $lat, mixed $lng) {
    expect(GeoPoint::of($lat, $lng))->toBeNull();
})->with([
    'no latitude' => [null, 5.5],
    'text' => ['north', 5.5],
    'latitude over 90' => [90.1, 5.5],
    'longitude under -180' => [43.3, -180.1],
    'infinite' => [INF, 5.5],
]);

test('numbers given as text are read', function () {
    expect(GeoPoint::of('43.2927', '5.5701')?->toArray())->toBe(['lat' => 43.2927, 'lng' => 5.5701]);
});

test('distances are great-circle distances, in metres', function () {
    $paris = GeoPoint::of(48.8566, 2.3522);
    $lyon = GeoPoint::of(45.7640, 4.8357);

    expect($paris->distanceTo($lyon))->toBeGreaterThan(391_000)->toBeLessThan(393_000)
        ->and($paris->distanceTo($paris))->toBe(0.0);
});
