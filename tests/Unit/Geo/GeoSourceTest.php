<?php

declare(strict_types=1);

use Pollora\MeiliScout\Geo\GeoSource;

test('a place is read from one meta key holding both coordinates', function (mixed $value, ?array $expected) {
    expect(GeoSource::of('agency', 'location')->point(['location' => $value])?->toArray())->toBe($expected);
})->with([
    'ACF Google Map' => [['address' => 'Aubagne', 'lat' => '43.2927', 'lng' => '5.5701', 'zoom' => 14], ['lat' => 43.2927, 'lng' => 5.5701]],
    'Meta Box map' => ['43.2927,5.5701,14', ['lat' => 43.2927, 'lng' => 5.5701]],
    'an empty field' => ['', null],
    'an address without coordinates' => [['address' => 'Aubagne'], null],
]);

test('a place is read from two meta keys', function () {
    $source = GeoSource::of('shop', ['lat' => 'latitude', 'lng' => 'longitude']);

    expect($source->keys())->toBe(['latitude', 'longitude'])
        ->and($source->point(['latitude' => '45.764', 'longitude' => '4.8357'])?->toArray())->toBe(['lat' => 45.764, 'lng' => 4.8357])
        ->and($source->point(['latitude' => '45.764']))->toBeNull();
});

test('a source names a post type and its keys', function (string $postType, mixed $source) {
    expect(fn () => GeoSource::of($postType, $source))->toThrow(InvalidArgumentException::class);
})->with([
    'no post type' => ['', 'location'],
    'no key' => ['agency', ''],
    'one key of two' => ['agency', ['lat' => 'latitude']],
]);
