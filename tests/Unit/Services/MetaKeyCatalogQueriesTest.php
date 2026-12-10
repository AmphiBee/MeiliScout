<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Pollora\MeiliScout\Services\MetaKeyCatalog;

require_once __DIR__.'/indexingDoubles.php';

beforeEach(fn () => freshIndexingState());
afterEach(fn () => restoreIndexingState());

it('counts the posts of each key by type, most used first, without WordPress\'s own keys', function () {
    $wpdb = fakeWpdb(results: [[
        ['meta_key' => 'color', 'post_type' => 'post', 'posts' => '2'],
        ['meta_key' => '_edit_lock', 'post_type' => 'post', 'posts' => '50'],
        ['meta_key' => 'size', 'post_type' => 'post', 'posts' => '3'],
        ['meta_key' => 'price', 'post_type' => 'post', 'posts' => '4'],
        ['meta_key' => 'price', 'post_type' => 'page', 'posts' => '1'],
        ['meta_key' => 'brand', 'post_type' => 'page', 'posts' => '3'],
    ]]);

    expect((new MetaKeyCatalog)->keys(['post', 'page']))->toBe([
        ['key' => 'price', 'posts' => 5, 'post_types' => ['post' => 4, 'page' => 1]],
        ['key' => 'brand', 'posts' => 3, 'post_types' => ['page' => 3]],
        ['key' => 'size', 'posts' => 3, 'post_types' => ['post' => 3]],
        ['key' => 'color', 'posts' => 2, 'post_types' => ['post' => 2]],
    ])
        ->and($wpdb->queries[0]['values'])->toBe(['page', 'post', 'publish'])
        ->and($wpdb->queries[0]['sql'])->toContain('p.post_type IN (%s,%s) AND p.post_status IN (%s)');
});

it('counts the terms of each key by taxonomy, most used first', function () {
    $wpdb = fakeWpdb(results: [[
        ['meta_key' => 'icon', 'taxonomy' => 'category', 'terms' => '1'],
        ['meta_key' => 'color', 'taxonomy' => 'post_tag', 'terms' => '2'],
        ['meta_key' => 'color', 'taxonomy' => 'category', 'terms' => '2'],
    ]]);

    expect((new MetaKeyCatalog)->termKeys(['post_tag', 'category']))->toBe([
        ['key' => 'color', 'terms' => 4, 'taxonomies' => ['post_tag' => 2, 'category' => 2]],
        ['key' => 'icon', 'terms' => 1, 'taxonomies' => ['category' => 1]],
    ])
        ->and($wpdb->queries[0]['values'])->toBe(['category', 'post_tag']);
});

it('reads the table once an hour, whatever the order the types are asked in', function (string $method) {
    $wpdb = fakeWpdb(results: [[['meta_key' => 'price', 'post_type' => 'post', 'taxonomy' => 'post', 'posts' => 1, 'terms' => 1]]]);
    $catalog = new MetaKeyCatalog;

    $first = $catalog->{$method}(['post', 'page']);
    $second = $catalog->{$method}(['page', 'post']);

    expect($second)->toBe($first)
        ->and($wpdb->queries)->toHaveCount(1)
        ->and(wpCalls('set_transient')[0][2])->toBe(3600);
})->with(['keys', 'termKeys']);

it('reads nothing when no type is asked', function (string $method) {
    $wpdb = fakeWpdb();

    expect((new MetaKeyCatalog)->{$method}([]))->toBe([])
        ->and($wpdb->queries)->toBe([]);
})->with(['keys', 'termKeys']);

it('guesses the type of each key from a sample of its filled values', function (string $objectType, string $table) {
    $wpdb = fakeWpdb(columns: [['12', '14'], []]);

    expect((new MetaKeyCatalog)->types(['price', 'note'], $objectType))->toBe(['price' => MetaKeyCatalog::TYPE_NUMBER, 'note' => MetaKeyCatalog::TYPE_EMPTY])
        ->and($wpdb->queries[0]['sql'])->toContain("FROM {$table} WHERE meta_key = %s AND meta_value <> ''")
        ->and($wpdb->queries[0]['values'])->toBe(['price', 50]);
})->with([
    'posts' => ['post', 'wp_postmeta'],
    'terms' => ['term', 'wp_termmeta'],
]);
