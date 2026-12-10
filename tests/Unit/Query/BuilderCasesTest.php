<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\BuilderCases;

use Pollora\MeiliScout\Query\Builders\DateQueryBuilder;
use Pollora\MeiliScout\Query\Builders\MetaQueryBuilder;
use Pollora\MeiliScout\Query\Builders\OrderBuilder;
use Pollora\MeiliScout\Query\Builders\PostFieldsBuilder;
use Pollora\MeiliScout\Query\Builders\QueryBuilderInterface;
use Pollora\MeiliScout\Query\Builders\TaxQueryBuilder;
use Pollora\MeiliScout\Query\Builders\TypeStatusBuilder;
use Pollora\MeiliScout\Query\QueryVars;
use Pollora\MeiliScout\Query\UnsupportedQuery;
use Pollora\MeiliScout\Query\WPQueryAdapter;
use Pollora\MeiliScout\Services\MetaValueFlags;

require_once __DIR__.'/queryClasses.php';
require_once __DIR__.'/queryPagePath.php';

beforeEach(function () {
    unset($GLOBALS['logged_in'], $GLOBALS['post_counts'], $GLOBALS['posts'], $GLOBALS['capabilities'], $GLOBALS['is_admin'], $GLOBALS['doing_ajax']);
    $GLOBALS['wp_options'] = [
        'meiliscout/indexed_meta_keys' => ['price'],
        'meiliscout/contains_filter' => true,
    ];
    MetaValueFlags::reset();
});
afterEach(function () {
    $GLOBALS['wp_options'] = [];
    MetaValueFlags::reset();
});

/**
 * @param  array<string, mixed>  $vars
 * @param  array<string, mixed>  $state  Properties WordPress parsed on the query
 * @return list<string>
 */
function filtersOf(QueryBuilderInterface $builder, array $vars, array $state = []): array
{
    $query = new \WP_Query($vars);

    foreach ($state as $property => $value) {
        $query->{$property} = $value;
    }

    $params = [];
    $builder->build(new WPQueryAdapter($query), $params);

    return $params['filter'] ?? [];
}

it('compares times as WP_Date_Query does', function (array $clause, array $expected) {
    expect(filtersOf(new DateQueryBuilder, ['date_query' => [$clause]]))->toBe($expected);
})->with([
    'hour and minute' => [['hour' => 9, 'minute' => 30], ['(date_parts.post_date.hm = 9.3)']],
    'hour, minute and second' => [['hour' => 9, 'minute' => 30, 'second' => 5], ['(date_parts.post_date.hms = 9.3005)']],
    'minute and second' => [['minute' => 30, 'second' => 5], ['(date_parts.post_date.ms = 0.3005)']],
    'a minute alone' => [['minute' => 30], ['(date_parts.post_date.minute = 30)']],
    'hour and second, which compare nothing' => [['hour' => 9, 'second' => 5], []],
    'each unit of a list' => [['hour' => [9, 10], 'minute' => [0], 'compare' => 'IN'], ['(date_parts.post_date.hour IN [9, 10] AND date_parts.post_date.minute IN [0])']],
    'a list of nothing' => [['hour' => ['x'], 'compare' => 'IN'], []],
    'a range' => [['hour' => [9, 12], 'compare' => 'BETWEEN'], ['((date_parts.post_date.hour >= 9 AND date_parts.post_date.hour <= 12))']],
    'outside a range' => [['day' => [2, 4], 'compare' => 'NOT BETWEEN'], ['((date_parts.post_date.day < 2 OR date_parts.post_date.day > 4))']],
    'a range of no number' => [['hour' => ['a', 'b'], 'compare' => 'BETWEEN'], []],
]);

it('falls back on a time that is no number', function () {
    expect(fn () => filtersOf(new DateQueryBuilder, ['date_query' => [['hour' => 'noon', 'minute' => 5]]]))
        ->toThrow(UnsupportedQuery::class, 'unsupported_date_value');
});

it('numbers weeks from the day the site starts them', function () {
    $GLOBALS['wp_options']['start_of_week'] = 0;

    expect(filtersOf(new DateQueryBuilder, ['date_query' => [['week' => 3]]]))->toBe(['(date_parts.post_date.week_0 = 3)']);
});

it('falls back on a date column without parts', function () {
    expect(fn () => filtersOf(new DateQueryBuilder, ['date_query' => [['year' => 2026, 'column' => 'comment_date']]]))
        ->toThrow(UnsupportedQuery::class, 'unsupported_date_column:comment_date');
});

it('compares a meta with an empty value through IS EMPTY', function (string $compare, mixed $value, string $expected) {
    expect(filtersOf(new MetaQueryBuilder, ['meta_query' => [['key' => 'price', 'compare' => $compare, 'value' => $value]]]))->toBe(["({$expected})"]);
})->with([
    'equal' => ['=', '', 'metas.price IS EMPTY'],
    'different' => ['!=', '', '(metas.price EXISTS AND metas.price IS NOT EMPTY)'],
    'in, with others' => ['IN', ['', 'a'], "(metas.price IS EMPTY OR metas.price IN ['a'])"],
    'in, alone' => ['IN', [''], 'metas.price IS EMPTY'],
    'not in, with others' => ['NOT IN', ['', 'a'], "(metas.price EXISTS AND metas.price IS NOT EMPTY AND metas.price NOT IN ['a'])"],
    'not in, alone' => ['NOT IN', [''], '(metas.price EXISTS AND metas.price IS NOT EMPTY)'],
]);

it('translates a LIKE of nothing as the wildcard it is', function (string $compare, string $expected) {
    expect(filtersOf(new MetaQueryBuilder, ['meta_query' => [['key' => 'price', 'compare' => $compare, 'value' => '  ']]]))->toBe(["({$expected})"]);
})->with([
    ['LIKE', 'metas.price EXISTS'],
    ['NOT LIKE', 'post_type IN []'],
]);

it('falls back on a meta clause it cannot compare', function (array $clause, array $flags, string $reason) {
    $GLOBALS['wp_options']['meiliscout/meta_value_flags'] = ['price' => $flags];

    expect(fn () => filtersOf(new MetaQueryBuilder, ['meta_query' => [['key' => 'price', ...$clause]]]))
        ->toThrow(UnsupportedQuery::class, $reason);
})->with([
    'a list compared as one value' => [['compare' => '>', 'value' => [1, 2]], [], 'unsupported_meta_value'],
    'a LIKE of a list' => [['compare' => 'LIKE', 'value' => ['a']], [], 'unsupported_meta_value'],
    'a compare that is no string' => [['compare' => ['='], 'value' => 1], [], 'unsupported_compare'],
    'an empty value among several rows' => [['value' => ''], ['multiple' => true], 'multivalued_meta:price'],
    'a text range among several rows' => [['compare' => 'BETWEEN', 'value' => ['a', 'b']], ['multiple' => true], 'multivalued_meta:price'],
    'a number cast over text' => [['value' => 1, 'type' => 'NUMERIC'], ['non_numeric' => true], 'meta_not_numeric:price'],
    'text asked as a number' => [['value' => 'abc', 'type' => 'NUMERIC'], [], 'invalid_number'],
]);

it('writes a boolean as 1 or 0 for a numeric cast', function (bool $value, string $expected) {
    expect(filtersOf(new MetaQueryBuilder, ['meta_query' => [['key' => 'price', 'value' => $value, 'type' => 'SIGNED']]]))->toBe(["(metas.price = {$expected})"]);
})->with([[true, '1'], [false, '0']]);

it('falls back on a value that is no scalar', function () {
    expect(fn () => filtersOf(new MetaQueryBuilder, ['meta_query' => [['key' => 'price', 'value' => new \stdClass]]]))
        ->toThrow(UnsupportedQuery::class, 'unsupported_value:stdClass');
});

it('restricts a post mime type as WordPress turns it into LIKE', function (mixed $mime, array $expected) {
    expect(filtersOf(new PostFieldsBuilder, ['post_mime_type' => $mime]))->toBe($expected);
})->with([
    'a whole type' => ['image/png', ["(post_mime_type = 'image/png')"]],
    'groups and subgroups' => ['video, */pdf', ["(mime_group = 'video' OR mime_subgroup = 'pdf')"]],
    'anything' => ['%', []],
    'a bare star' => ['*', []],
]);

it('falls back on a mime pattern it cannot express', function () {
    expect(fn () => filtersOf(new PostFieldsBuilder, ['post_mime_type' => 'ima*/png']))
        ->toThrow(UnsupportedQuery::class, 'unsupported_arg:post_mime_type');
});

it('restricts to the page WordPress queried for a pagename', function () {
    expect(filtersOf(new PostFieldsBuilder, ['pagename' => 'about'], ['queried_object_id' => 12]))->toBe(['ID = 12'])
        ->and(wpCalls('get_page_by_path'))->toBe([]);
});

it('finds a page by its path', function (mixed $page, array $expected) {
    wpStub('get_page_by_path', $page);

    expect(filtersOf(new PostFieldsBuilder, ['pagename' => 'team'], ['query' => ['pagename' => 'about/team'], 'queried_object_id' => null]))->toBe($expected)
        ->and(wpCalls('get_page_by_path'))->toBe([['about/team']]);
})->with([
    'found' => [fn () => new \WP_Post(7), ['ID = 7']],
    'no such page' => [null, ['ID = 0']],
]);

it('looks for a path among the hierarchical types asked for', function () {
    wpStub('get_post_type_object', fn (string $type) => (object) ['hierarchical' => $type !== 'post', 'query_var' => $type]);
    wpStub('get_page_by_path', fn (string $path, string $output, string $type) => $type === 'doc' ? new \WP_Post(31) : null);

    $filters = filtersOf(new PostFieldsBuilder, ['pagename' => 'intro', 'post_type' => ['post', 'page', 'doc']], ['query' => ['doc' => 'guide/intro'], 'queried_object_id' => null]);

    expect($filters)->toBe(['ID = 31'])
        ->and(array_column(wpCalls('get_page_by_path'), 2))->toBe(['page', 'doc'])
        ->and(array_column(wpCalls('get_page_by_path'), 0))->toBe(['guide/intro', 'guide/intro']);
});

it('falls back when the path asked for is lost', function () {
    expect(fn () => filtersOf(new PostFieldsBuilder, ['pagename' => 'team'], ['query' => [], 'queried_object_id' => null]))
        ->toThrow(UnsupportedQuery::class, 'unsupported_arg:pagename');
});

it('does not restrict the page of the posts', function () {
    $GLOBALS['wp_options']['show_on_front'] = 'page';
    $GLOBALS['wp_options']['page_for_posts'] = 12;

    expect(filtersOf(new PostFieldsBuilder, ['pagename' => 'blog'], ['queried_object_id' => 12]))->toBe([]);
});

it('reads a comment count only when it names a value', function (mixed $count, array $expected) {
    expect(filtersOf(new PostFieldsBuilder, ['comment_count' => $count]))->toBe($expected);
})->with([
    'a number' => ['3', ['comment_count = 3']],
    'a compare' => [['value' => 2, 'compare' => '>='], ['comment_count >= 2']],
    'an unknown compare' => [['value' => 2, 'compare' => 'LIKE'], ['comment_count = 2']],
    'no value' => [['compare' => '>'], []],
]);

it('falls back on a menu_order that is no number', function () {
    expect(fn () => filtersOf(new PostFieldsBuilder, ['menu_order' => 'first']))->toThrow(UnsupportedQuery::class, 'unsupported_arg:menu_order');
});

it('reads the status of the parent of attachments on a taxonomy archive', function () {
    $filters = filtersOf(new TypeStatusBuilder, ['post_status' => 'publish', 'post_type' => 'post'], ['is_tax' => true, 'query' => []]);

    expect($filters)->toBe(["post_type = 'post'", "(post_status = 'publish' OR (post_status = 'inherit' AND parent_status = 'publish'))"]);
});

it('does not read it on an archive asked for posts only', function () {
    $filters = filtersOf(new TypeStatusBuilder, ['post_status' => 'publish', 'post_type' => 'post'], ['is_tax' => true, 'query' => ['post_type' => 'post']]);

    expect($filters)->toBe(["post_type = 'post'", "post_status = 'publish'"]);
});

it('falls back on a status the index does not hold', function () {
    expect(fn () => filtersOf(new TypeStatusBuilder, ['post_status' => 'draft']))->toThrow(UnsupportedQuery::class, 'unindexed_status:draft');
});

it('answers nothing for a taxonomy that does not exist', function () {
    wpStub('taxonomy_exists', false);
    $GLOBALS['wp_options']['meiliscout/schema_version'] = ['posts' => 6];

    expect(filtersOf(new TaxQueryBuilder, ['tax_query' => [['taxonomy' => 'ghost', 'terms' => [1]]]]))->toBe(['(post_type IN [])']);
});

it('translates operators on the flat terms of an old index', function (array $clause, string $expected) {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 1;

    expect(filtersOf(new TaxQueryBuilder, ['tax_query' => [['taxonomy' => 'category', 'field' => 'slug', ...$clause]]]))->toBe($expected === '' ? [] : ["({$expected})"]);
})->with([
    'in' => [['terms' => ['a', 'b']], "(terms.taxonomy = 'category' AND terms.slug IN ['a', 'b'])"],
    'not in' => [['terms' => 'a', 'operator' => 'NOT IN'], "NOT (terms.taxonomy = 'category' AND terms.slug IN ['a'])"],
    'and' => [['terms' => ['a', 'b'], 'operator' => 'AND'], "(terms.taxonomy = 'category' AND terms.slug = 'a' AND terms.slug = 'b')"],
    'exists' => [['operator' => 'EXISTS'], "terms.taxonomy = 'category'"],
    'not exists' => [['operator' => 'NOT EXISTS'], "NOT terms.taxonomy = 'category'"],
    'no terms' => [[], ''],
    'an empty list' => [['terms' => []], ''],
]);

it('reads the taxonomies parsed by WordPress, and none for a single post', function () {
    $query = new \WP_Query(['tax_query' => [['taxonomy' => 'raw']]]);
    $query->tax_query = new \WP_Tax_Query([['taxonomy' => 'parsed']]);

    expect(QueryVars::taxQuery(new WPQueryAdapter($query)))->toBe([['taxonomy' => 'parsed']]);

    $query->is_singular = true;

    expect(QueryVars::taxQuery(new WPQueryAdapter($query)))->toBe([]);
});

it('reads the meta query parsed by WordPress over the raw vars', function () {
    $query = new \WP_Query(['meta_key' => 'raw']);
    $query->meta_query = new \WP_Meta_Query([['key' => 'parsed']]);

    expect(QueryVars::metaQuery(new WPQueryAdapter($query)))->toBe([['key' => 'parsed']]);
});

it('derives the post types of a custom taxonomy archive from its taxonomy', function (array $queried, array $expected) {
    wpStub('get_post_types', ['post' => 'post', 'film' => 'film', 'attachment' => 'attachment']);
    wpStub('get_object_taxonomies', fn (string $type) => $type === 'film' ? ['genre'] : ['category']);
    wpStub('get_taxonomies_for_attachments', ['media_tag']);
    $query = new \WP_Query;
    $query->is_tax = true;
    $query->tax_query = new \WP_Tax_Query(queried_terms: $queried);

    expect(QueryVars::postTypes(new WPQueryAdapter($query)))->toBe($expected);
})->with([
    'the types having it' => [['genre' => []], ['film']],
    'attachments' => [['media_tag' => []], ['attachment']],
    'none: any type' => [['orphan' => []], ['post', 'film', 'attachment']],
]);

it('sorts a title as the old indexes held it, and nothing else', function () {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = 2;
    $build = function (string $orderby): array {
        $params = [];
        (new OrderBuilder)->build(new WPQueryAdapter(new \WP_Query(['orderby' => $orderby, 'order' => 'ASC'])), $params);

        return $params;
    };

    expect($build('title')['sort'])->toBe(['post_title:asc'])
        ->and(fn () => $build('modified'))->toThrow(UnsupportedQuery::class, 'schema_too_old');
});

it('writes through the adapter to the query', function () {
    $query = new \WP_Query;
    (new WPQueryAdapter($query))->set('paged', 3);

    expect($query->get('paged'))->toBe(3);
});
