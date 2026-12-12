<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Geo;

/**
 * A place on Earth: a latitude and a longitude, in degrees.
 */
final readonly class GeoPoint
{
    public const float MAX_LATITUDE = 90.0;

    public const float MAX_LONGITUDE = 180.0;

    /**
     * The mean radius of the Earth, in metres: what Meilisearch measures distances with.
     */
    private const float EARTH_RADIUS = 6_371_008.8;

    private function __construct(
        public float $lat,
        public float $lng,
    ) {}

    /**
     * Null when either is not a number, or out of range.
     */
    public static function of(mixed $lat, mixed $lng): ?self
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        if (! is_finite($lat) || ! is_finite($lng) || abs($lat) > self::MAX_LATITUDE || abs($lng) > self::MAX_LONGITUDE) {
            return null;
        }

        return new self($lat, $lng);
    }

    /**
     * The great-circle distance, in metres (haversine).
     */
    public function distanceTo(self $other): float
    {
        $latDelta = deg2rad($other->lat - $this->lat);
        $lngDelta = deg2rad($other->lng - $this->lng);
        $a = sin($latDelta / 2) ** 2 + cos(deg2rad($this->lat)) * cos(deg2rad($other->lat)) * sin($lngDelta / 2) ** 2;

        return 2 * self::EARTH_RADIUS * asin(min(1.0, sqrt($a)));
    }

    /**
     * As a document holds it, in `_geo`.
     *
     * @return array{lat: float, lng: float}
     */
    public function toArray(): array
    {
        return ['lat' => $this->lat, 'lng' => $this->lng];
    }
}
