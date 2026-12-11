<?php

declare(strict_types=1);

use Meilisearch\Contracts\TasksQuery;
use Pollora\MeiliScout\Geo\GeoSources;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\PostSingleIndexer;

/*
 * Posts with a place, on a real Meilisearch: within a distance, inside a box,
 * nearest first; and no post when Meilisearch does not answer.
 */

const GEO_ITEST_KEY = 'itest_location';

/**
 * Saves pages and indexes them (whatever the site's real-time indexing), then waits for Meilisearch.
 *
 * @param  array<string, array{0: float, 1: float}|null>  $places  Title => [lat, lng], null for none
 * @return array<string, int> Title => id
 */
function geoItestPages(array $places, string $status = 'publish'): array
{
    $ids = [];

    foreach ($places as $title => $place) {
        $ids[$title] = wp_insert_post([
            'post_type' => 'page',
            'post_status' => $status,
            'post_title' => $title,
            'meta_input' => $place === null ? [] : [GEO_ITEST_KEY => ['address' => $title, 'lat' => (string) $place[0], 'lng' => (string) $place[1]]],
        ]);
        (new PostSingleIndexer)->indexPost($ids[$title]);
    }

    geoItestWait();

    return $ids;
}

/**
 * Waits for Meilisearch to process every task queued so far.
 */
function geoItestWait(): void
{
    $client = ClientFactory::getClient();

    for ($attempt = 0; $attempt < 100 && $client->getTasks((new TasksQuery)->setStatuses(['enqueued', 'processing'])->setLimit(1))->getTotal() > 0; $attempt++) {
        usleep(100_000);
    }
}

/**
 * A geo query, which Meilisearch must have answered.
 *
 * @param  array<string, mixed>  $vars
 */
function geoItestServed(array $vars): WP_Query
{
    $query = new WP_Query(['post_type' => 'page', 'post__in' => array_values(test()->pages), 'posts_per_page' => 10, ...$vars]);

    expect($query->meiliscout['reason'] ?? null)->toBeNull()
        ->and($query->meiliscout['served'])->toBeTrue();

    return $query;
}

/**
 * @return list<string>
 */
function geoItestTitles(WP_Query $query): array
{
    return array_map(static fn (WP_Post $post): string => $post->post_title, $query->posts);
}

beforeEach(function () {
    GeoSources::declare('page', GEO_ITEST_KEY);
    $this->pages = geoItestPages([
        'Geo Aubagne' => [43.2927, 5.5701],
        'Geo Marseille' => [43.2965, 5.3698],
        'Geo Aix' => [43.5297, 5.4474],
        'Geo Lyon' => [45.7640, 4.8357],
        'Geo nowhere' => null,
    ]);
    $this->draft = geoItestPages(['Geo draft in Marseille' => [43.2965, 5.3698]], 'draft');
});

afterEach(function () {
    foreach ([...$this->pages, ...$this->draft] as $id) {
        wp_delete_post($id, true);
        (new PostSingleIndexer)->removePost($id);
    }

    geoItestWait();
    GeoSources::reset();
});

test('a radius keeps the published posts placed within it', function () {
    $query = geoItestServed(['meiliscout_geo' => ['lat' => 43.2965, 'lng' => 5.3698, 'radius' => 20000], 'orderby' => 'title', 'order' => 'ASC']);

    expect($query->meiliscout['params']['filter'])->toContain('_geoRadius(43.2965, 5.3698, 20000)')
        ->and(geoItestTitles($query))->toBe(['Geo Aubagne', 'Geo Marseille']);
})->group('integration');

test('ordering by distance puts the nearest first, each post with its distance', function () {
    $query = geoItestServed(['meiliscout_geo' => ['lat' => 43.2927, 'lng' => 5.5701], 'orderby' => 'distance']);

    expect(geoItestTitles($query))->toBe(['Geo Aubagne', 'Geo Marseille', 'Geo Aix', 'Geo Lyon'])
        ->and($query->posts[0]->distance)->toBe(0)
        ->and($query->posts[1]->distance)->toBeGreaterThan(16_000)->toBeLessThan(17_000)
        ->and($query->meiliscout['distances'][$this->pages['Geo Marseille']])->toBe($query->posts[1]->distance);
})->group('integration');

test('bounds keep the posts placed inside a map\'s visible area', function () {
    $query = geoItestServed(['meiliscout_geo' => ['bounds' => ['north' => 44.0, 'east' => 6.0, 'south' => 43.0, 'west' => 5.0]], 'orderby' => 'title', 'order' => 'ASC']);

    expect(geoItestTitles($query))->toBe(['Geo Aix', 'Geo Aubagne', 'Geo Marseille'])
        ->and($query->meiliscout['distances'])->toBe([]);
})->group('integration');

test('pages of a geo query count and page like any other', function () {
    $query = geoItestServed(['meiliscout_geo' => ['lat' => 43.2927, 'lng' => 5.5701], 'orderby' => 'distance', 'posts_per_page' => 2, 'paged' => 2]);

    expect(geoItestTitles($query))->toBe(['Geo Aix', 'Geo Lyon'])
        ->and($query->found_posts)->toBe(4)
        ->and($query->max_num_pages)->toBe(2);
})->group('integration');

test('the rest of the query applies to the posts with a place', function () {
    $child = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Geo Marseille child', 'post_parent' => $this->pages['Geo Marseille'], 'meta_input' => [GEO_ITEST_KEY => ['lat' => '43.2965', 'lng' => '5.3698']]]);
    (new PostSingleIndexer)->indexPost($child);
    $this->pages['Geo Marseille child'] = $child;
    geoItestWait();

    $all = geoItestServed(['meiliscout_geo' => ['lat' => 43.2965, 'lng' => 5.3698, 'radius' => 1000], 'orderby' => 'title', 'order' => 'ASC']);
    $topLevel = geoItestServed(['meiliscout_geo' => ['lat' => 43.2965, 'lng' => 5.3698, 'radius' => 1000], 'post_parent' => 0]);

    expect(geoItestTitles($all))->toBe(['Geo Marseille', 'Geo Marseille child'])
        ->and(geoItestTitles($topLevel))->toBe(['Geo Marseille']);
})->group('integration');

test('a query for ids gets them nearest first', function () {
    $query = geoItestServed(['meiliscout_geo' => ['lat' => 45.764, 'lng' => 4.8357], 'orderby' => 'distance', 'fields' => 'ids']);

    expect($query->posts)->toBe([$this->pages['Geo Lyon'], $this->pages['Geo Aix'], $this->pages['Geo Marseille'], $this->pages['Geo Aubagne']]);
})->group('integration');

test('a geo query Meilisearch does not answer returns no post rather than every post', function (array $vars, string $reason) {
    $query = new WP_Query(['post_type' => 'page', 'post__in' => array_values($this->pages), ...$vars]);
    $ids = new WP_Query(['post_type' => 'page', 'post__in' => array_values($this->pages), 'fields' => 'ids', ...$vars]);

    expect($query->posts)->toBe([])
        ->and($query->found_posts)->toBe(0)
        ->and($query->max_num_pages)->toBe(0)
        ->and($query->meiliscout['geo_unserved'])->toBe($reason)
        ->and($ids->posts)->toBe([])
        ->and($ids->found_posts)->toBe(0);
})->with([
    'kept on MySQL' => [['use_meilisearch' => false, 'meiliscout_geo' => ['lat' => 43.2965, 'lng' => 5.3698, 'radius' => 20000]], 'not_served'],
    'a radius without a point' => [['meiliscout_geo' => ['radius' => 1000]], 'invalid_arg:meiliscout_geo'],
    'an order by distance without a point' => [['meiliscout_geo' => ['bounds' => ['north' => 46, 'east' => 6, 'south' => 43, 'west' => 4]], 'orderby' => 'distance'], 'invalid_arg:meiliscout_geo'],
])->group('integration');
