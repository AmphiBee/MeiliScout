<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Pollora\MeiliScout\Services\OrphanDocuments;

require_once __DIR__.'/indexingDoubles.php';

beforeEach(fn () => freshIndexingState());
afterEach(fn () => restoreIndexingState());

it('keeps the posts the database has with an indexed type and status', function () {
    update_option('meiliscout/indexed_post_types', ['post', 'page']);
    $wpdb = fakeWpdb(columns: [['2']]);

    expect(OrphanDocuments::existingInDatabase(new PlainPosts, [1, 2]))->toBe([2])
        ->and($wpdb->queries[0]['sql'])->toBe('SELECT ID FROM wp_posts WHERE ID IN (%d, %d) AND post_type IN (%s, %s) AND post_status IN (%s)')
        ->and($wpdb->queries[0]['values'])->toBe([1, 2, 'post', 'page', 'publish']);
});

it('keeps the terms the database has in an indexed taxonomy', function () {
    update_option('meiliscout/indexed_taxonomies', ['category']);
    $wpdb = fakeWpdb(columns: [['3']]);

    expect(OrphanDocuments::existingInDatabase(new PlainTerms, [3, 4]))->toBe([3])
        ->and($wpdb->queries[0]['sql'])->toBe('SELECT term_id FROM wp_term_taxonomy WHERE term_id IN (%d, %d) AND taxonomy IN (%s)')
        ->and($wpdb->queries[0]['values'])->toBe([3, 4, 'category']);
});

it('keeps nothing, without a query, once nothing of the kind is indexed', function (string $indexable) {
    $wpdb = fakeWpdb();

    expect(OrphanDocuments::existingInDatabase(new $indexable, [1]))->toBe([])
        ->and($wpdb->queries)->toBe([]);
})->with([PlainPosts::class, PlainTerms::class]);
