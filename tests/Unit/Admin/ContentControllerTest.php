<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Admin;

use Pollora\MeiliScout\Admin\Rest\ContentController;
use Pollora\MeiliScout\Embedders\Embedders;
use Pollora\MeiliScout\Fields\FieldRegistry;

require_once __DIR__.'/adminAreaFakes.php';

function labelled(string $name): object
{
    return (object) ['labels' => (object) ['name' => $name]];
}

/**
 * The meta keys the content has, as the catalog keeps them for an hour.
 *
 * @param  list<string>  $types
 * @param  array<string, int>  $keys  Posts by key
 */
function catalogued(array $types, array $keys): void
{
    sort($types);
    $GLOBALS['transients']['meiliscout_meta_keys_'.md5(implode(',', $types))] = array_map(
        fn (string $key, int $posts) => ['key' => $key, 'posts' => $posts, 'post_types' => [$types[0] => $posts]],
        array_keys($keys),
        $keys
    );
}

function termCatalogued(array $taxonomies, array $keys): void
{
    sort($taxonomies);
    $GLOBALS['transients']['meiliscout_term_meta_keys_'.md5(implode(',', $taxonomies))] = array_map(
        fn (string $key, int $terms) => ['key' => $key, 'terms' => $terms, 'taxonomies' => [$taxonomies[0] => $terms]],
        array_keys($keys),
        $keys
    );
}

function saveContent(array $params): array
{
    return (new ContentController)->update(new \WP_REST_Request($params))->get_data();
}

function metaKeys(array $params): array
{
    return (new ContentController)->metaKeys(new \WP_REST_Request($params))->get_data();
}

beforeEach(function () {
    freshSite();
    FieldRegistry::flush(true);
    $this->db = contentDb();

    wpStub('get_post_types', fn () => ['post' => labelled('Posts'), 'attachment' => labelled('Media')]);
    wpStub('get_taxonomies', fn () => ['category' => labelled('Categories'), 'post_format' => labelled('Formats')]);
    wpStub('wp_count_posts', fn () => (object) ['publish' => 4, 'inherit' => 9]);
    wpStub('wp_count_terms', '6');
});

afterEach(function () {
    FieldRegistry::flush(true);
    restoreDb();
    leaveSite();
});

it('offers the public types and taxonomies with what they hold, media included, post formats not', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];

    $data = (new ContentController)->show()->get_data();

    expect($data['post_types'])->toBe([
        ['name' => 'post', 'label' => 'Posts', 'count' => 4, 'selected' => true],
        ['name' => 'attachment', 'label' => 'Media', 'count' => 9, 'selected' => false],
    ])
        ->and($data['taxonomies'])->toBe([['name' => 'category', 'label' => 'Categories', 'count' => 6, 'selected' => false]]);
});

it('shows the selected keys, named and typed by their declaration, else by their values', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/indexed_meta_keys'] = ['featured', 'price'];
    $GLOBALS['wp_options']['meiliscout/non_indexable_meta_keys'] = ['price', 'colour'];
    FieldRegistry::declare('featured', ['label' => 'Featured', 'group' => 'Shop', 'source' => 'theme', 'type' => 'boolean']);
    catalogued(['post'], ['price' => 3]);
    $this->db->values['post'] = ['price' => ['10', '12.5'], 'featured' => ['0', '1']];

    $data = (new ContentController)->show()->get_data();

    expect($data['meta_keys'][0])->toBe(['key' => 'featured', 'label' => 'Featured', 'group' => 'Shop', 'source' => 'theme', 'type' => 'boolean', 'posts' => 0, 'post_types' => []])
        ->and($data['meta_keys'][1])->toBe(['key' => 'price', 'label' => null, 'group' => null, 'source' => null, 'type' => 'number', 'posts' => 3, 'post_types' => ['post' => 3]])
        ->and($data['meta_key_total'])->toBe(1);
});

it('lists the keys queries missed that are still not indexed', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_meta_keys'] = ['price'];
    $GLOBALS['wp_options']['meiliscout/non_indexable_meta_keys'] = ['price', 'colour'];
    $GLOBALS['wp_options']['meiliscout/non_indexable_term_meta_keys'] = ['icon'];

    $data = (new ContentController)->show()->get_data();

    expect($data['missed_meta_keys'])->toBe(['colour'])
        ->and($data['missed_term_meta_keys'])->toBe(['icon']);
});

it('saves only the types and taxonomies the site offers', function () {
    saveContent(['post_types' => ['post', 'secret_type'], 'taxonomies' => ['post_format', 'category'], 'meta_keys' => ['price', 'price']]);

    expect($GLOBALS['wp_options']['meiliscout/indexed_post_types'])->toBe(['post'])
        ->and($GLOBALS['wp_options']['meiliscout/indexed_taxonomies'])->toBe(['category'])
        ->and($GLOBALS['wp_options']['meiliscout/indexed_meta_keys'])->toBe(['price'])
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/indexed_term_meta_keys')
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/index_private');
});

it('forgets that the keys now indexed were missed', function () {
    $GLOBALS['wp_options']['meiliscout/non_indexable_meta_keys'] = ['price', 'colour'];
    $GLOBALS['wp_options']['meiliscout/non_indexable_term_meta_keys'] = ['icon', 'rank'];

    saveContent(['meta_keys' => ['price'], 'term_meta_keys' => ['icon']]);

    expect($GLOBALS['wp_options']['meiliscout/non_indexable_meta_keys'])->toBe(['colour'])
        ->and($GLOBALS['wp_options']['meiliscout/non_indexable_term_meta_keys'])->toBe(['rank'])
        ->and($GLOBALS['wp_options']['meiliscout/indexed_term_meta_keys'])->toBe(['icon']);
});

it('indexes private content only when told', function () {
    expect(saveContent(['index_private' => true])['index_private'])->toBeTrue()
        ->and(saveContent([])['index_private'])->toBeTrue()
        ->and(saveContent(['index_private' => false])['index_private'])->toBeFalse();
});

it('saves the order of the searched fields', function () {
    saveContent(['searchable' => ['content_text', 'guid', 'post_title']]);

    expect($GLOBALS['wp_options']['meiliscout/searchable_attributes'])->toBe(['content_text', 'post_title']);
});

it('saves weights over the order of the fields, and removes them when emptied', function () {
    saveContent(['post_types' => ['post'], 'weights' => ['post' => ['post_title' => 8]], 'searchable' => ['post_title']]);

    expect($GLOBALS['wp_options']['meiliscout/search_weights'])->toBe(['post' => ['post_title' => 8.0]])
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/searchable_attributes');

    saveContent(['post_types' => ['post'], 'weights' => []]);

    expect($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/search_weights');
});

it('previews weights that are not saved on the posts of an indexed type', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $meili = (new FakeMeili(['POST /multi-search' => ['hits' => [], 'query' => '', 'processingTimeMs' => 1, 'limit' => 5, 'offset' => 0, 'estimatedTotalHits' => 0]]))->install();

    $data = (new ContentController)->previewWeights(new \WP_REST_Request(['type' => 'post', 'q' => 'bee', 'weights' => ['post_title' => 7]]))->get_data();
    $body = $meili->sent('POST', '/multi-search')[0]['body'];

    expect($data)->toBe(['hits' => []])
        ->and(json_encode($body))->toContain('"weight":7')->toContain('example_test_posts')
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/search_weights');
});

it('previews nothing for a type that is not indexed, or without Meilisearch', function (string $type, bool $reachable) {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $meili = (new FakeMeili)->install($reachable);

    $data = (new ContentController)->previewWeights(new \WP_REST_Request(['type' => $type]))->get_data();

    expect($data)->toBe(['hits' => []])->and($meili->requests)->toBe([]);
})->with(['another type' => ['page', true], 'unreachable' => ['post', false]]);

it('says why a preview failed', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    (new FakeMeili(['POST /multi-search' => [400, ['message' => 'not filterable', 'code' => 'invalid', 'type' => 'invalid_request', 'link' => '']]]))->install();

    $data = (new ContentController)->previewWeights(new \WP_REST_Request(['type' => 'post', 'q' => 'bee']))->get_data();

    expect($data['hits'])->toBe([])->and($data['error'])->toContain('not filterable');
});

it('asks nothing about embedders when none is declared', function () {
    Embedders::reset();

    expect((new ContentController)->embedders()->get_data())->toBe([]);
});

it('says the embedders cannot be read without Meilisearch', function () {
    $GLOBALS['filters']['meiliscout/embedders'] = ['posts' => ['default' => ['source' => 'userProvided', 'dimensions' => 3]]];
    Embedders::reset();

    $response = (new ContentController)->embedders();
    Embedders::reset();

    expect($response->get_error_code())->toBe('meiliscout_unreachable');
});

it('asks Meilisearch for the state of the declared embedders, and logs what it cannot read', function () {
    $GLOBALS['filters']['meiliscout/embedders'] = ['posts' => ['default' => ['source' => 'userProvided', 'dimensions' => 3]]];
    Embedders::reset();
    $meili = (new FakeMeili)->install();

    $log = logged(fn () => (new ContentController)->embedders());
    Embedders::reset();

    expect($meili->sent('GET', '/indexes/example_test_posts/stats'))->not->toBe([])
        ->and($log)->toContain('could not read the state of the index example_test_posts');
});

it('suggests the named fields first, then the keys of the content', function () {
    FieldRegistry::declare('colour', ['label' => 'Colour', 'type' => 'text', 'source' => 'theme']);
    catalogued(['post'], ['price' => 5, 'colour' => 2, '_wp_page_template' => 9, '_edit_lock' => 9, '_thumbnail_id' => 3, 'weight' => 1]);
    $this->db->values['post'] = ['price' => ['10']];

    $data = metaKeys(['post_types' => ['post'], 'exclude' => ['weight']]);

    expect(array_column($data['keys'], 'key'))->toBe(['colour', 'price'])
        ->and($data['total'])->toBe(2)
        ->and($data['keys'][0])->toMatchArray(['registered' => true, 'posts' => 2, 'label' => 'Colour', 'type' => 'text'])
        ->and($data['keys'][1])->toMatchArray(['registered' => false, 'posts' => 5, 'label' => null, 'type' => 'number']);
});

it('searches the keys whatever their case, in the indexed types by default', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    catalogued(['post'], ['Price_HT' => 5, 'colour' => 2]);

    expect(array_column(metaKeys(['search' => 'price'])['keys'], 'key'))->toBe(['Price_HT']);
});

it('lists only the fields of a source when one is asked for', function () {
    FieldRegistry::declare('colour', ['label' => 'Colour', 'source' => 'theme']);
    catalogued(['post'], ['price' => 5]);

    expect(array_column(metaKeys(['post_types' => ['post'], 'source' => 'theme'])['keys'], 'key'))->toBe(['colour']);
});

it('lists twenty keys at most, and counts them all', function () {
    catalogued(['post'], array_fill_keys(array_map(fn (int $i) => "key_{$i}", range(1, 25)), 1));

    $data = metaKeys(['post_types' => ['post']]);

    expect($data['keys'])->toHaveCount(20)->and($data['total'])->toBe(25);
});

it('suggests the meta keys of terms, of the indexed taxonomies by default', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['category'];
    termCatalogued(['category'], ['icon' => 4, 'Icon_alt' => 2, 'rank' => 1]);
    $this->db->values['term'] = ['Icon_alt' => ['2026-01-01']];

    $data = metaKeys(['kind' => 'term', 'search' => 'icon', 'exclude' => ['icon']]);

    expect($data)->toBe(['total' => 1, 'keys' => [['key' => 'Icon_alt', 'terms' => 2, 'taxonomies' => ['category' => 2], 'type' => 'date']]]);
});
