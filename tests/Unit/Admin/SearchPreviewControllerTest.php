<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Admin;

use Pollora\MeiliScout\Admin\Rest\SearchPreviewController;
use Pollora\MeiliScout\Diagnostics\QueryParity;

require_once __DIR__.'/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['current_user_id'] = 8;

    wpStub('get_object_taxonomies', fn () => [
        'category' => (object) ['public' => true],
        'post_format' => (object) ['public' => true],
        'internal' => (object) ['public' => false],
    ]);
    wpStub('get_post_type_object', fn (string $type) => $type === 'post' ? (object) ['labels' => (object) ['singular_name' => 'Article']] : null);
    wpStub('get_taxonomy', (object) ['labels' => (object) ['name' => 'Categories']]);
    wpStub('get_edit_post_link', fn (int $id) => "https://example.test/edit/{$id}");
    $term = new \WP_Term;
    [$term->slug, $term->name] = ['honey', 'Honey'];
    wpStub('get_terms', [$term]);
});

afterEach(function () {
    leaveSite();
    unset($GLOBALS['current_user_id']);
});

const SEARCH = 'POST /indexes/example_test_posts/search';

function preview(array $params): mixed
{
    return (new SearchPreviewController)->search(new \WP_REST_Request($params));
}

it('searches published posts as the site does, with the search key', function () {
    $GLOBALS['wp_options']['meiliscout/meili_search_key'] = 'configured';
    $meili = (new FakeMeili([SEARCH => searchAnswer()]))->install();

    $data = preview(['q' => ' <b>bee</b> '])->get_data();
    $sent = $meili->sent('POST', '/indexes/example_test_posts/search');

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['key'])->toBe('search-key')
        ->and($sent[0]['body'])->toMatchArray([
            'q' => 'bee',
            'filter' => "post_status IN ['publish']",
            'facets' => ['post_type', 'taxonomies.category.slug'],
            'limit' => 20,
        ])
        ->and($data['index'])->toBe('example_test_posts')
        ->and($data['request'])->toBe(['index' => 'example_test_posts', 'q' => 'bee', 'filter' => "post_status IN ['publish']", 'facets' => ['post_type', 'taxonomies.category.slug'], 'limit' => 20])
        ->and($data['processing_time_ms'])->toBe(3);
});

it('filters by type and term, quoting the values, and counts each facet without its own filter', function () {
    $meili = (new FakeMeili([SEARCH => searchAnswer()]))->install();

    preview(['post_types' => ['post', "o'brien"], 'terms' => ['category' => ['honey'], 'internal' => ['x'], 'unknown' => ['y']]]);
    $filters = array_column(array_column($meili->sent('POST', '/indexes/example_test_posts/search'), 'body'), 'filter');

    expect($filters)->toBe([
        "post_status IN ['publish'] AND post_type IN ['post', 'o\\'brien'] AND taxonomies.category.slug IN ['honey']",
        "post_status IN ['publish'] AND taxonomies.category.slug IN ['honey']",
        "post_status IN ['publish'] AND post_type IN ['post', 'o\\'brien']",
    ]);
});

it('filters on the flat terms of an index built before 2.0', function () {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 1;
    $meili = (new FakeMeili([SEARCH => searchAnswer()]))->install();

    preview(['terms' => ['category' => ['honey']]]);

    expect($meili->requests[0]['body']['filter'])->toEndWith("AND terms.slug IN ['honey']")
        ->and($meili->requests[0]['body']['facets'])->toBe(['post_type']);
});

it('escapes the highlighted text before marking the matches', function () {
    (new FakeMeili([SEARCH => searchAnswer([[
        'ID' => 5,
        'post_type' => 'post',
        'post_title' => 'unformatted',
        '_formatted' => ['post_title' => "<script>\u{E000}bee\u{E001}</script>", 'post_excerpt' => '', 'content_text' => "a \u{E000}bee\u{E001} & co"],
        'terms' => [['name' => 'Honey'], ['name' => 'Honey'], 'junk'],
        'url' => 'https://example.test/bee/',
    ]], total: 31)]))->install();

    $data = preview(['q' => 'bee'])->get_data();

    expect($data['total'])->toBe(31)
        ->and($data['hits'])->toBe([[
            'id' => 5,
            'post_type' => 'post',
            'type_label' => 'Article',
            'title' => '&lt;script&gt;<mark>bee</mark>&lt;/script&gt;',
            'excerpt' => 'a <mark>bee</mark> &amp; co',
            'terms' => ['Honey'],
            'url' => 'https://example.test/bee/',
            'edit_url' => 'https://example.test/edit/5',
        ]]);
});

it('prefers the excerpt, and names an unknown type by its slug', function () {
    (new FakeMeili([SEARCH => searchAnswer([['ID' => 6, 'post_type' => 'book', 'post_title' => 'Plain', '_formatted' => ['post_excerpt' => 'short', 'content_text' => 'long']]])]))->install();

    $hit = preview([])->get_data()['hits'][0];

    expect($hit['excerpt'])->toBe('short')
        ->and($hit['title'])->toBe('Plain')
        ->and($hit['type_label'])->toBe('book');
});

it('labels the facets, the most counted terms first', function () {
    (new FakeMeili([SEARCH => searchAnswer(facets: ['post_type' => ['post' => 4], 'taxonomies.category.slug' => ['wax' => 1, 'honey' => 3]])]))->install();

    $facets = preview([])->get_data()['facets'];

    expect($facets['post_type'])->toBe([['value' => 'post', 'label' => 'Article', 'count' => 4]])
        ->and($facets['taxonomies'])->toBe([['taxonomy' => 'category', 'label' => 'Categories', 'values' => [
            ['value' => 'honey', 'label' => 'Honey', 'count' => 3],
            ['value' => 'wax', 'label' => 'wax', 'count' => 1],
        ]]]);
});

it('says why a search failed', function () {
    (new FakeMeili)->install();

    $response = preview([]);

    expect($response->get_error_code())->toBe('meiliscout_search_failed')
        ->and($response->get_error_data())->toBe(['status' => 502]);
});

it('keeps the counts it has when a facet cannot be counted again', function () {
    (new FakeMeili([SEARCH => fn (array $request) => $request['body']['limit'] === 0
        ? [500, ['message' => 'no', 'code' => 'internal', 'type' => 'internal', 'link' => '']]
        : searchAnswer(facets: ['post_type' => ['post' => 2]])]))->install();

    expect(preview(['post_types' => ['post']])->get_data()['facets']['post_type'][0]['count'])->toBe(2);
});

it('says Meilisearch cannot be reached', function () {
    $response = preview([]);

    expect($response->get_error_code())->toBe('meiliscout_unreachable')
        ->and($response->get_error_data())->toBe(['status' => 503]);
});

it('refuses query arguments that are not an object', function () {
    $response = (new SearchPreviewController)->wpQuery(new \WP_REST_Request(['args' => 'cat=3']));

    expect($response->get_error_code())->toBe('meiliscout_invalid_args')
        ->and($response->get_error_data())->toBe(['status' => 400]);
});

it('runs the compared queries as the user testing, whatever the arguments say', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['category'];

    $data = (new SearchPreviewController)->wpQuery(new \WP_REST_Request(['args' => ['_user' => 1, 'use_meilisearch' => false]]))->get_data();

    expect(array_unique(array_column(wpCalls('wp_set_current_user'), 0)))->toBe([8])
        ->and($data)->toHaveKeys(['outcome', 'reason', 'notes', 'mysql', 'meilisearch', 'params']);
});

it('compares term queries when asked', function () {
    // The stand-in WP_Term_Query has no query(): a term comparison errors where a post one does not
    $data = (new SearchPreviewController)->wpQuery(new \WP_REST_Request(['args' => ['_user' => 1], 'kind' => 'terms', 'mode' => 'count']))->get_data();

    expect($data['outcome'])->toBe(QueryParity::ERROR)
        ->and($data['notes'][0])->toContain('WP_Term_Query')
        ->and(array_unique(array_column(wpCalls('wp_set_current_user'), 0)))->toBe([8]);
});
