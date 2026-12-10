<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Diagnostics;

use Pollora\MeiliScout\Diagnostics\QueryParity;
use Pollora\MeiliScout\Diagnostics\SiteData;

require_once __DIR__.'/fakeSite.php';

beforeEach(function () {
    $this->wpdb = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wp_options'] = [];
    $GLOBALS['wpdb'] = siteDatabase();
    wpStub('get_users', []);
    wpStub('get_terms', []);
});
afterEach(function () {
    $GLOBALS['wpdb'] = $this->wpdb;
    $GLOBALS['wp_options'] = [];
});

/**
 * @param  array<string, mixed>  $answers
 * @param  list<string>  $metaKeys
 * @return array<string, mixed>
 */
function collectedFrom(array $answers, array $metaKeys = ['k']): array
{
    $GLOBALS['wp_options']['meiliscout/indexed_meta_keys'] = $metaKeys;
    $GLOBALS['wpdb'] = siteDatabase($answers);

    return SiteData::collect();
}

it('gives nothing for what an empty site lacks', function () {
    $data = SiteData::collect();

    expect($data)->toMatchArray([
        'posts' => [], 'post_name' => null, 'page_path' => null, 'admin' => 0, 'writer' => 0, 'author' => 0, 'author_nicename' => null,
        'category' => null, 'custom_type' => null, 'custom_term' => null, 'numeric_meta' => null, 'string_meta' => null, 'date_meta' => null,
        'unindexed_meta' => null, 'year' => 0, 'title' => null, 'multivalued_meta' => null, 'structured_meta' => null, 'empty_meta' => null,
        'attachment' => null, 'search_word' => null, 'search_phrase' => null,
    ]);
});

it('takes the date, title and search words from the first post, keeping words of five letters', function () {
    wpStub('get_post_field', fn (string $field, int $id) => ['post_date' => '2025-03-09 10:00:00', 'post_title' => "L'abeille: une ruche, des fleurs!", 'post_name' => "post-{$id}", 'post_parent' => 0][$field]);
    $data = collectedFrom(["post_type = 'post' AND post_status = 'publish' ORDER BY ID" => range(11, 21)], []);

    expect($data)->toMatchArray([
        'post_name' => 'post-16', 'post_name2' => 'post-20',
        'year' => 2025, 'month' => 3, 'day' => 9, 'week' => 10,
        'title' => "L'abeille: une ruche, des fleurs!",
        'search_word' => 'abeille', 'search_phrase' => 'abeille ruche',
    ]);
});

it('picks the pages, authors and users the cases point at', function () {
    wpStub('get_post_field', fn (string $field) => $field === 'post_parent' ? '3' : '');
    wpStub('get_page_uri', 'about/team');
    wpStub('get_users', fn (array $args) => isset($args['role']) ? ['1'] : ['7']);
    wpStub('get_user_by', (object) ['user_nicename' => 'maya']);

    $data = collectedFrom([
        'post_parent > 0 ORDER BY ID' => '9',
        'post_parent NOT IN (0, 3)' => '4',
        'GROUP BY post_author' => [(object) ['id' => '5', 'n' => 1], (object) ['id' => '6', 'n' => 3]],
    ], []);

    expect($data)->toMatchArray([
        'child_page' => 9, 'parent_page' => 3, 'other_parent' => 4, 'page_path' => 'about/team',
        'admin' => 1, 'writer' => 7, 'author' => 5, 'author2' => 6, 'author_nicename' => 'maya',
    ])
        ->and(wpCalls('get_user_by'))->toBe([['id', 5]]);
});

it('takes the terms with the most posts, in rank order', function () {
    wpStub('get_terms', fn (array $args) => $args['taxonomy'] === 'category'
        ? array_slice([(object) ['term_id' => '2', 'slug' => 'news', 'name' => 'News', 'term_taxonomy_id' => '12']], 0, $args['number'])
        : new \WP_Error('invalid_taxonomy'));
    $data = SiteData::collect();

    expect($data['category'])->toBe(['id' => 2, 'slug' => 'news', 'name' => 'News', 'tt_id' => 12])
        ->and($data['category2'])->toBeNull()
        ->and($data['tag'])->toBeNull();
});

it('takes the indexed custom type with the most posts, and a term of its own taxonomy', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post', 'ghost', 'book', 'film'];
    wpStub('post_type_exists', fn (string $type) => $type !== 'ghost');
    wpStub('wp_count_posts', fn (string $type) => (object) ['publish' => ['book' => 2, 'film' => 8][$type] ?? 100]);
    wpStub('get_object_taxonomies', fn (string $type) => [
        (object) ['name' => 'category', '_builtin' => true, 'query_var' => 'category_name'],
        (object) ['name' => 'hidden', '_builtin' => false, 'query_var' => false],
        (object) ['name' => 'genre', '_builtin' => false, 'query_var' => 'genre'],
    ]);
    wpStub('get_terms', fn (array $args) => [(object) ['term_id' => 1, 'slug' => $args['taxonomy'].'-term', 'name' => 'T', 'term_taxonomy_id' => 1]]);

    $data = SiteData::collect();

    expect($data['custom_type'])->toBe('film')
        ->and($data['custom_term'])->toBe(['taxonomy' => 'genre', 'slug' => 'genre-term', 'query_var' => 'genre']);
});

it('picks a numeric meta with its quartiles', function () {
    $data = collectedFrom([
        'ORDER BY COUNT(*) DESC LIMIT 1' => 'product',
        "pm.meta_value <> ''" => ['100', '9', '30', '20', '4'],
    ]);

    expect($data['numeric_meta'])->toBe(['key' => 'k', 'type' => 'product', 'median' => 20, 'low' => 9, 'high' => 30])
        ->and($data['string_meta'])->toBeNull()
        ->and($data['date_meta'])->toBeNull();
});

it('picks a date meta with its median day', function () {
    $data = collectedFrom([
        'ORDER BY COUNT(*) DESC LIMIT 1' => 'event',
        "pm.meta_value <> ''" => ['2025-05-01 10:00:00', '2025-01-01', '2025-03-01', '2025-04-01'],
    ]);

    expect($data['date_meta'])->toBe(['key' => 'k', 'type' => 'event', 'median' => '2025-03-01'])
        ->and($data['numeric_meta'])->toBeNull();
});

it('picks a text meta with its two commonest values', function () {
    wpStub('is_serialized', false);
    $data = collectedFrom([
        'ORDER BY COUNT(*) DESC LIMIT 1' => 'product',
        "pm.meta_value <> ''" => ['green', 'yellow', 'yellow', 'yellow', 'green', 'red'],
    ]);

    expect($data['string_meta'])->toBe(['key' => 'k', 'type' => 'product', 'values' => ['yellow', 'green'], 'fragment' => 'ell']);
});

it('picks no meta it cannot compare', function (array $values, bool $serialized) {
    wpStub('is_serialized', $serialized);
    $data = collectedFrom(['ORDER BY COUNT(*) DESC LIMIT 1' => 'product', "pm.meta_value <> ''" => $values]);

    expect([$data['numeric_meta'], $data['string_meta'], $data['date_meta']])->toBe([null, null, null]);
})->with([
    'too few values' => [['1', '2', '3'], false],
    'a single distinct text' => [['aaaa', 'aaaa', 'aaaa', 'aaaa'], false],
    'a too short text' => [['ab', 'ab', 'cd', 'ab'], false],
    'serialized arrays' => [['a:0:{}', 'a:1:{}', 'b', 'c'], true],
]);

it('picks the metas with several, empty and serialized values', function () {
    wpStub('get_post_meta', ['first', 'second']);
    $data = collectedFrom([
        'GROUP BY pm.post_id, p.post_type HAVING' => (object) ['post_id' => '4', 'post_type' => 'book'],
        "WHERE meta_key = 'k' AND meta_value = ''" => '2',
        "pm.meta_value LIKE 'a:%' LIMIT 1" => 'film',
        "pm.meta_value = '' LIMIT 1" => 'post',
    ]);

    expect($data['multivalued_meta'])->toBe(['key' => 'k', 'type' => 'book', 'value' => 'second', 'other' => 'first', 'has_empty' => true])
        ->and($data['structured_meta'])->toBe(['key' => 'k', 'type' => 'film'])
        ->and($data['empty_meta'])->toBe(['key' => 'k', 'type' => 'post'])
        ->and(wpCalls('get_post_meta'))->toBe([[4, 'k', false]]);
});

it('picks no empty meta among keys with several values', function () {
    $data = collectedFrom([
        "pm.meta_value = '' LIMIT 1" => 'post',
        "SELECT post_id FROM wp_postmeta WHERE meta_key = 'k'" => '4',
    ]);

    expect($data['empty_meta'])->toBeNull();
});

it('picks the first public meta that is not indexed', function () {
    $data = collectedFrom([
        'ORDER BY COUNT(*) DESC LIMIT 50' => [(object) ['meta_key' => 'k', 'post_type' => 'post'], (object) ['meta_key' => 'other', 'post_type' => 'page']],
    ]);

    expect($data['unindexed_meta'])->toBe(['key' => 'other', 'type' => 'page'])
        ->and(QueryParity::isIndexedMetaKey('k'))->toBeTrue()
        ->and(QueryParity::isIndexedMetaKey('other'))->toBeFalse();
});

it('picks an attachment with its parent, and a term it shares when there is one', function (?object $term, ?string $taxonomy, ?string $slug) {
    $data = collectedFrom([
        "a.post_type = 'attachment' AND a.post_status = 'inherit'" => (object) ['ID' => '8', 'post_name' => 'photo', 'post_parent' => '2'],
        'FROM wp_term_relationships' => $term,
    ], []);

    expect($data['attachment'])->toBe(['id' => 8, 'slug' => 'photo', 'parent' => 2, 'taxonomy' => $taxonomy, 'term' => $slug]);
})->with([
    'with a term' => [(object) ['taxonomy' => 'media_tag', 'slug' => 'bees'], 'media_tag', 'bees'],
    'without' => [null, null, null],
]);
