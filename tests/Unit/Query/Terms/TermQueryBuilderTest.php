<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms;

use Pollora\MeiliScout\Query\Terms\TermQueryBuilder;
use Pollora\MeiliScout\Query\Terms\TermQueryPlan;
use Pollora\MeiliScout\Query\UnsupportedQuery;
use Pollora\MeiliScout\Services\MetaValueFlags;

require_once __DIR__.'/termFixtures.php';

beforeEach(function () {
    $GLOBALS['wp_options'] = [];
    wpStub('sanitize_term_field', fn (string $field, string $value) => $value);
});
afterEach(function () {
    $GLOBALS['wp_options'] = [];
    unset($GLOBALS['listings_wordpress']);
    MetaValueFlags::reset();
});

/**
 * @param  array<string, mixed>  $vars
 * @param  array<int|string, mixed>|null  $metaQuery
 * @param  array<int, list<int>>|null  $objectTerms
 */
function buildTermPlan(array $vars, ?array $metaQuery = null, ?array $objectTerms = null, mixed $where = []): TermQueryPlan
{
    return (new TermQueryBuilder)->build(ParsedTermQuery::with($vars, $metaQuery, $where), $objectTerms);
}

it('reads what is left to do in PHP from the query', function () {
    $plan = buildTermPlan(['taxonomy' => ['k' => 'category'], 'fields' => 'ids', 'child_of' => '4', 'hierarchical' => true, 'hide_empty' => true, 'pad_counts' => true, 'number' => '5', 'offset' => '2', 'update_term_meta_cache' => false]);

    expect($plan)
        ->taxonomies->toBe(['category'])
        ->fields->toBe('ids')
        ->childOf->toBe(4)
        ->hierarchical->toBeTrue()
        ->hideEmpty->toBeTrue()
        ->padCounts->toBeTrue()
        ->number->toBe(5)
        ->offset->toBe(2)
        ->updateMetaCache->toBeFalse();
});

it('asks for every field by default, and never walks a hierarchy to count', function () {
    expect(buildTermPlan(['fields' => null]))->fields->toBe('all')
        ->and(buildTermPlan(['fields' => 'count', 'hierarchical' => true]))->hierarchical->toBeFalse();
});

it('lets WordPress page in SQL only when it does not walk the tree', function (array $vars, bool $limited) {
    expect(buildTermPlan(['number' => 3, ...$vars]))->limited->toBe($limited);
})->with([
    'a plain list' => [[], true],
    'no number' => [['number' => 0], false],
    'hierarchical' => [['hierarchical' => true], false],
    'child_of' => [['child_of' => 2], false],
    'a parent' => [['parent' => 0], false],
]);

it('translates each restriction into its filter', function (array $vars, array $filters) {
    expect(buildTermPlan($vars))->filters->toBe($filters);
})->with([
    'nothing' => [[], []],
    'taxonomies' => [['taxonomy' => ['category', 'post_tag']], ["taxonomy IN ['category', 'post_tag']"]],
    'include' => [['include' => [3, '7']], ['term_id IN [3, 7]']],
    'name' => [['name' => ' Été '], ["name_sort IN ['été']"]],
    'names, quoted' => [['name' => ["O'Neil", 'B']], ["name_sort IN ['o\\'neil', 'b']"]],
    'slugs' => [['slug' => ['a', 'b']], ["slug IN ['a', 'b']"]],
    'term_taxonomy_id' => [['term_taxonomy_id' => ['4', 5]], ['term_taxonomy_id IN [4, 5]']],
    'parent' => [['parent' => '9'], ['parent = 9']],
    'the root' => [['parent' => 0], ['parent = 0']],
    'hide_empty' => [['hide_empty' => true], ['count > 0']],
    'hide_empty in a hierarchy' => [['hide_empty' => true, 'hierarchical' => true], []],
]);

it('sanitizes names as WordPress stores them, in the queried taxonomy', function () {
    wpStub('sanitize_term_field', fn () => 'Rock \\&amp; Roll');

    expect(buildTermPlan(['taxonomy' => 'genre', 'name' => 'Rock & Roll'])->filters[1])->toBe("name_sort IN ['rock &amp; roll']")
        ->and(wpCalls('sanitize_term_field'))->toBe([['name', 'Rock & Roll', 0, 'genre', 'db']]);
});

it('sanitizes slugs as WordPress does', function () {
    $GLOBALS['listings_wordpress'] = true;

    expect(buildTermPlan(['slug' => 'My Slug'])->filters)->toBe(["slug IN ['my-slug']"]);
});

it('excludes the ids WordPress worked out', function () {
    $plan = buildTermPlan([], where: ['exclusions' => ' t.term_id NOT IN (4, 8,4,) ']);

    expect($plan->filters)->toBe(['term_id NOT IN [4, 8]']);
});

it('falls back when it cannot read the exclusions', function (mixed $where) {
    expect(fn () => buildTermPlan([], where: $where))->toThrow(UnsupportedQuery::class, 'unsupported_exclusions');
})->with([
    'written by a plugin' => [['exclusions' => "t.term_id NOT IN (4) AND t.name != 'x'"]],
    'not a string' => [['exclusions' => ['t.term_id NOT IN (4)']]],
    'no clauses at all' => ['nope'],
]);

it('translates LIKE and search with CONTAINS when the instance has it', function (array $vars, string $filter) {
    $GLOBALS['wp_options'] = ['meiliscout/contains_filter' => true];
    $plan = buildTermPlan($vars);

    expect($plan->filters)->toBe([$filter])
        ->and($plan->q)->toBeNull()
        ->and($plan->relevance)->toBeFalse();
})->with([
    'name__like' => [['name__like' => 'GAR'], "name_sort CONTAINS 'gar'"],
    'description__like' => [['description__like' => 'Bee'], "description_fold CONTAINS 'bee'"],
    'search' => [['search' => 'HIVE'], "(name_sort CONTAINS 'hive' OR slug CONTAINS 'hive')"],
]);

it('falls back for a LIKE it cannot translate', function (bool $contains, array $vars, string $reason) {
    $GLOBALS['wp_options'] = ['meiliscout/contains_filter' => $contains];

    expect(fn () => buildTermPlan($vars))->toThrow(UnsupportedQuery::class, $reason);
})->with([
    'without CONTAINS' => [false, ['name__like' => 'a'], 'unsupported_compare:LIKE'],
    'a list' => [true, ['description__like' => ['a']], 'unsupported_arg:description__like'],
]);

it('ranks a search by relevance without CONTAINS, and does not sort it', function () {
    $plan = buildTermPlan(['search' => 'hive', 'orderby' => 'name']);

    expect($plan)->q->toBe('hive')->relevance->toBeTrue()->sort->toBe([])->filters->toBe([]);
});

it('restricts to the terms of the posts object_ids names', function (array $objectTerms, string $filter) {
    $plan = buildTermPlan(['object_ids' => [1, 2]], objectTerms: $objectTerms);

    expect($plan->filters)->toBe([$filter])->and($plan->objectTerms)->toBe($objectTerms);
})->with([
    'their terms, once each' => [[1 => [5, 6], 2 => [6, 7]], 'term_id IN [5, 6, 7]'],
    'posts with no term' => [[1 => []], 'taxonomy IN []'],
    'no post' => [[], 'taxonomy IN []'],
]);

it('falls back for object_ids it cannot answer', function (array $vars, ?array $objectTerms, string $reason) {
    expect(fn () => buildTermPlan(['object_ids' => 1, ...$vars], objectTerms: $objectTerms))->toThrow(UnsupportedQuery::class, $reason);
})->with([
    'terms not read' => [[], null, 'unsupported_arg:object_ids'],
    'one row per post' => [['fields' => 'all_with_object_id'], [1 => [2]], 'unsupported_fields:all_with_object_id'],
]);

it('filters on the term metas WordPress parsed, not on the shortcuts', function () {
    $GLOBALS['wp_options'] = ['meiliscout/indexed_term_meta_keys' => ['color']];
    $plan = buildTermPlan(['meta_key' => 'ignored', 'meta_value' => 'x'], ['relation' => 'OR', ['key' => 'color', 'value' => 'red'], ['key' => 'color', 'value' => 'blue']]);

    expect($plan->filters)->toBe(["(metas.color = 'red' OR metas.color = 'blue')"]);
});

it('sorts on the attribute of orderby', function (string $orderby, string $order, array $sort) {
    expect(buildTermPlan(['orderby' => $orderby, 'order' => $order])->sort)->toBe($sort);
})->with([
    'name' => ['name', 'ASC', ['name_sort:asc']],
    'any case' => ['Count', 'desc', ['count:desc']],
    'description' => ['description', 'asc', ['description_sort:asc']],
    'slug' => ['slug', 'DESC', ['slug:desc']],
    'term_group' => ['term_group', 'ASC', ['term_group:asc']],
    'parent' => ['parent', 'ASC', ['parent:asc']],
    'taxonomy' => ['taxonomy', 'ASC', ['taxonomy:asc']],
    'term_taxonomy_id' => ['term_taxonomy_id', 'ASC', ['term_taxonomy_id:asc']],
    'term_id' => ['term_id', 'ASC', ['term_id:asc']],
    'id' => ['id', 'ASC', ['term_id:asc']],
    'empty' => ['', 'ASC', ['term_id:asc']],
    'term_order without object_ids' => ['term_order', 'ASC', ['term_id:asc']],
    'an empty order is descending' => ['name', '', ['name_sort:desc']],
    'an unknown order is the name' => ['whatever', 'ASC', ['name_sort:asc']],
    'none' => ['none', 'ASC', []],
]);

it('does not sort a count', function () {
    expect(buildTermPlan(['fields' => 'count', 'orderby' => 'name'])->sort)->toBe([]);
});

it('orders on a list given with include or slug__in', function (array $vars, array $expected) {
    expect(buildTermPlan($vars))->listOrder->toBe($expected)->sort->toBe([]);
})->with([
    'include' => [['orderby' => 'include', 'order' => 'ASC', 'include' => [9, 4]], ['field' => 'term_id', 'values' => [9, 4], 'desc' => false]],
    'slug__in, descending' => [['orderby' => 'slug__in', 'order' => 'DESC', 'slug' => ['b', 'a']], ['field' => 'slug', 'values' => ['b', 'a'], 'desc' => true]],
]);

it('sorts by name when there is no list to order on', function (array $vars) {
    expect(buildTermPlan(['order' => 'ASC', ...$vars]))->listOrder->toBeNull()->sort->toBe(['name_sort:asc']);
})->with([
    'no include' => [['orderby' => 'include']],
    'a single slug' => [['orderby' => 'slug__in', 'slug' => 'a']],
]);

it('falls back on term_order with object_ids', function () {
    expect(fn () => buildTermPlan(['orderby' => 'term_order', 'object_ids' => 1], objectTerms: [1 => [2]]))
        ->toThrow(UnsupportedQuery::class, 'unsupported_orderby:term_order');
});

it('sorts on the meta of the clause orderby names', function (string $orderby, string $attribute) {
    $GLOBALS['wp_options'] = ['meiliscout/indexed_term_meta_keys' => ['color', 'rank']];
    $metaQuery = ['relation' => 'AND', 'first' => ['key' => 'color'], ['relation' => 'OR', 'second' => ['key' => 'rank']]];

    expect(buildTermPlan(['orderby' => $orderby, 'order' => 'ASC'], $metaQuery)->sort)->toBe([$attribute.':asc']);
})->with([
    'meta_value' => ['meta_value', 'metas.color'],
    'meta_value_num' => ['meta_value_num', 'metas.color'],
    'the primary key' => ['color', 'metas.color'],
    'the primary clause' => ['first', 'metas.color'],
    'a nested clause' => ['second', 'metas.rank'],
    'a name that is no clause' => ['other', 'name_sort'],
]);

it('falls back on a meta it cannot sort as MySQL does', function (array $options, string $reason) {
    $GLOBALS['wp_options'] = $options;

    expect(fn () => buildTermPlan(['orderby' => 'meta_value'], [['key' => 'color']]))
        ->toThrow(UnsupportedQuery::class, $reason);
})->with([
    'not indexed' => [[], 'unindexed_meta:color'],
    'several values per term' => [['meiliscout/indexed_term_meta_keys' => ['color'], 'meiliscout/term_meta_value_flags' => ['color' => ['multiple' => true]]], 'unsupported_orderby:meta_value'],
]);

it('folds a text as the LIKE of MySQL compares it, spaces kept', function () {
    expect(TermQueryBuilder::fold('  ÉTÉ  '))->toBe('  été  ');
});
