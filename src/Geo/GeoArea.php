<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Geo;

use Pollora\MeiliScout\Contracts\QueryInterface;
use Pollora\MeiliScout\Query\UnsupportedQuery;

/**
 * What the meiliscout_geo query var asks for: the posts with a place, within
 * a distance of a point and/or inside a box (a map's visible area), and the
 * point distances are measured from.
 *
 * ```php
 * 'meiliscout_geo' => ['lat' => 43.29, 'lng' => 5.57, 'radius' => 50000],
 * 'meiliscout_geo' => ['bounds' => ['north' => 51.1, 'east' => 9.6, 'south' => 41.3, 'west' => -5.2]],
 * 'orderby' => 'distance', // nearest first; needs lat and lng, else no post
 * ```
 */
final readonly class GeoArea
{
    public const string QUERY_VAR = 'meiliscout_geo';

    public const string ORDERBY = 'distance';

    /**
     * The order of `'orderby' => 'distance'`, whatever `order` says.
     */
    public const string NEAREST_FIRST = 'ASC';

    private const string INVALID = 'invalid_arg:'.self::QUERY_VAR;

    private const array WHOLE_EARTH = [
        'north' => GeoPoint::MAX_LATITUDE,
        'east' => GeoPoint::MAX_LONGITUDE,
        'south' => -GeoPoint::MAX_LATITUDE,
        'west' => -GeoPoint::MAX_LONGITUDE,
    ];

    /**
     * @param  GeoPoint|null  $origin  Where distances are measured from
     * @param  float|null  $radius  In metres, around the origin
     * @param  array{north: float, east: float, south: float, west: float}|null  $bounds
     */
    private function __construct(
        public ?GeoPoint $origin,
        public ?float $radius,
        public ?array $bounds,
    ) {}

    /**
     * The area a query asks for; null when it asks for none.
     *
     * @throws UnsupportedQuery When the var is not an area, or the query orders by distance from no point
     */
    public static function of(QueryInterface $query): ?self
    {
        $value = $query->get(self::QUERY_VAR);

        if (self::isEmpty($value)) {
            return null;
        }

        if (! is_array($value)) {
            throw new UnsupportedQuery(self::INVALID);
        }

        $area = new self(self::origin($value), self::radius($value), self::bounds($value));

        if (! $area->isComplete() || (self::ordersByDistance($query) && ! $area->origin instanceof GeoPoint)) {
            throw new UnsupportedQuery(self::INVALID);
        }

        return $area;
    }

    /**
     * Whether query vars ask for an area (a value of meiliscout_geo, valid or not).
     *
     * @param  array<string, mixed>  $queryVars
     */
    public static function askedBy(array $queryVars): bool
    {
        return ! self::isEmpty($queryVars[self::QUERY_VAR] ?? null);
    }

    /**
     * Whether a query orders by distance.
     */
    public static function ordersByDistance(QueryInterface $query): bool
    {
        $orderby = $query->get('orderby');

        if (is_array($orderby)) {
            return array_key_exists(self::ORDERBY, $orderby);
        }

        return is_string($orderby) && in_array(self::ORDERBY, explode(' ', urldecode($orderby)), true);
    }

    /**
     * Meilisearch's filter: only the documents with a place, in the area.
     */
    public function filter(): string
    {
        $filters = [];

        if ($this->radius !== null && $this->origin instanceof GeoPoint) {
            $filters[] = sprintf('_geoRadius(%s, %s, %s)', self::number($this->origin->lat), self::number($this->origin->lng), self::number($this->radius));
        }

        $bounds = $this->bounds ?? self::WHOLE_EARTH;

        // Also what keeps the documents without a place out when only a point is given
        if ($this->bounds !== null || $filters === []) {
            $filters[] = sprintf(
                '_geoBoundingBox([%s, %s], [%s, %s])',
                self::number($bounds['north']),
                self::number($bounds['east']),
                self::number($bounds['south']),
                self::number($bounds['west'])
            );
        }

        return implode(' AND ', $filters);
    }

    /**
     * What Meilisearch sorts on to order by distance from the origin.
     *
     * @throws UnsupportedQuery Without an origin
     */
    public function sortAttribute(): string
    {
        if (! $this->origin instanceof GeoPoint) {
            throw new UnsupportedQuery(self::INVALID);
        }

        return sprintf('_geoPoint(%s, %s)', self::number($this->origin->lat), self::number($this->origin->lng));
    }

    /**
     * A point, a box, or both; a radius only around a point.
     */
    private function isComplete(): bool
    {
        $hasOrigin = $this->origin instanceof GeoPoint;

        return ($hasOrigin || $this->bounds !== null) && ($this->radius === null || $hasOrigin);
    }

    private static function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }

    /**
     * @param  array<mixed>  $value
     *
     * @throws UnsupportedQuery When lat or lng is given without a valid point
     */
    private static function origin(array $value): ?GeoPoint
    {
        if (! isset($value['lat']) && ! isset($value['lng'])) {
            return null;
        }

        return GeoPoint::of($value['lat'] ?? null, $value['lng'] ?? null) ?? throw new UnsupportedQuery(self::INVALID);
    }

    /**
     * @param  array<mixed>  $value
     *
     * @throws UnsupportedQuery When the radius is not a positive number
     */
    private static function radius(array $value): ?float
    {
        $radius = $value['radius'] ?? null;

        if ($radius === null) {
            return null;
        }

        if (! is_numeric($radius) || (float) $radius <= 0) {
            throw new UnsupportedQuery(self::INVALID);
        }

        return (float) $radius;
    }

    /**
     * @param  array<mixed>  $value
     * @return array{north: float, east: float, south: float, west: float}|null
     *
     * @throws UnsupportedQuery When the box is not one
     */
    private static function bounds(array $value): ?array
    {
        if (! isset($value['bounds'])) {
            return null;
        }

        $bounds = $value['bounds'];
        $northEast = is_array($bounds) ? GeoPoint::of($bounds['north'] ?? null, $bounds['east'] ?? null) : null;
        $southWest = is_array($bounds) ? GeoPoint::of($bounds['south'] ?? null, $bounds['west'] ?? null) : null;

        if (! $northEast instanceof GeoPoint || ! $southWest instanceof GeoPoint || $northEast->lat < $southWest->lat) {
            throw new UnsupportedQuery(self::INVALID);
        }

        return ['north' => $northEast->lat, 'east' => $northEast->lng, 'south' => $southWest->lat, 'west' => $southWest->lng];
    }

    /**
     * A number as a filter writes it, never in scientific notation.
     */
    private static function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.7F', $value), '0'), '.') ?: '0';
    }
}
