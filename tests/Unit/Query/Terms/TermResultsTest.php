<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms;

use Pollora\MeiliScout\Query\Terms\TermQueryPlan;
use Pollora\MeiliScout\Query\Terms\TermResults;
use Pollora\MeiliScout\Query\UnsupportedQuery;

require_once __DIR__.'/termFixtures.php';

const TERM_LIGHT = ['term_id', 'term_taxonomy_id', 'parent', 'count', 'tree_count', 'taxonomy', 'slug'];

beforeEach(function () {
    $GLOBALS['wp_options'] = [];
    databaseTerms();
});
afterEach(function () {
    $GLOBALS['wp_options'] = [];
});

/** @param  array<string, mixed>  $properties */
function termPlan(array $properties = []): TermQueryPlan
{
    $plan = new TermQueryPlan;

    foreach (['taxonomies' => ['category'], ...$properties] as $name => $value) {
        $plan->{$name} = $value;
    }

    return $plan;
}

function termResults($test, array $answers, ?array &$searches = null, int $total = 0): TermResults
{
    return new TermResults(termClient($test, $answers, $searches, $total), 'terms_index');
}

it('counts the matching terms without retrieving any, as a numeric string', function () {
    $results = termResults($this, [[]], $searches, 42);

    expect($results->get(termPlan(['fields' => 'count', 'filters' => ['count > 0']])))->toBe('42')
        ->and($searches)->toBe([['index' => 'terms_index', 'q' => '', 'params' => ['filter' => 'count > 0', 'hitsPerPage' => 0, 'page' => 1]]]);
});

it('answers a count as SQL does when it is limited', function (bool $limited, int $offset, ?string $expected) {
    $plan = termPlan(['fields' => 'count', 'limited' => $limited, 'number' => 5, 'offset' => $offset]);

    expect(termResults($this, [[]], $searches, 3)->get($plan))->toBe($expected);
})->with([
    'past the only row' => [true, 1, null],
    'from the first row' => [true, 0, '3'],
    'not limited' => [false, 4, '3'],
]);

it('counts one row per post and matching term when counting the terms of posts', function () {
    $plan = termPlan(['fields' => 'count', 'objectTerms' => [10 => [1, 2], 11 => [2, 3]]]);
    $results = termResults($this, [[['term_id' => 1], ['term_id' => 2]]], $searches);

    expect($results->get($plan))->toBe('3')
        ->and($searches[0]['params'])->toBe(['offset' => 0, 'limit' => 10000, 'attributesToRetrieve' => ['term_id']]);
});

it('falls back when there are as many terms as the index returns at most', function (array $properties) {
    $GLOBALS['wp_options'] = ['meiliscout/max_total_hits' => 2];
    $results = termResults($this, [[termHit(1), termHit(2)]]);

    expect(fn () => $results->get(termPlan($properties)))->toThrow(UnsupportedQuery::class, 'too_many_terms');
})->with([
    'listing terms' => [[]],
    'counting the terms of posts' => [['fields' => 'count', 'objectTerms' => [1 => [1]]]],
]);

it('asks Meilisearch for the page when WordPress pages in SQL', function () {
    $plan = termPlan(['limited' => true, 'number' => 2, 'offset' => 4, 'sort' => ['name_sort:asc'], 'fields' => 'ids']);
    $results = termResults($this, [[termHit(5), termHit(6)]], $searches);

    expect($results->get($plan))->toBe([5, 6])
        ->and($searches[0]['params'])->toBe(['sort' => ['name_sort:asc'], 'offset' => 4, 'limit' => 2, 'attributesToRetrieve' => TERM_LIGHT])
        ->and(wpCalls('_prime_term_caches'))->toBe([[[5, 6], false]]);
});

it('searches the words of a relevance search', function () {
    termResults($this, [[]], $searches)->get(termPlan(['q' => 'garden']));

    expect($searches[0]['q'])->toBe('garden')
        ->and($searches[0]['params'])->not->toHaveKey('q')
        ->and($searches[0]['params']['attributesToSearchOn'])->toBe(['name', 'slug']);
});

it('loads nothing when no term matches', function () {
    expect(termResults($this, [[]])->get(termPlan()))->toBe([])
        ->and(wpCalls('_prime_term_caches'))->toBe([])
        ->and(wpCalls('wp_lazyload_term_meta'))->toBe([]);
});

it('leaves out a term deleted since it was indexed', function () {
    databaseTerms(2);

    expect(termResults($this, [[termHit(1), termHit(2), termHit(3)]])->get(termPlan(['fields' => 'ids'])))->toBe([1, 3]);
});

it('gives the shape fields asks for', function (string $fields, array $expected) {
    expect(termResults($this, [[termHit(1), termHit(2)]])->get(termPlan(['fields' => $fields])))->toBe($expected);
})->with([
    'ids' => ['ids', [1, 2]],
    'tt_ids' => ['tt_ids', [101, 102]],
    'names' => ['names', ['Term 1', 'Term 2']],
    'slugs' => ['slugs', ['term-1', 'term-2']],
    'id=>parent' => ['id=>parent', [1 => 0, 2 => 1]],
    'id=>name' => ['id=>name', [1 => 'Term 1', 2 => 'Term 2']],
    'id=>slug' => ['id=>slug', [1 => 'term-1', 2 => 'term-2']],
]);

it('returns the terms themselves', function (string $fields) {
    $terms = termResults($this, [[termHit(1)]])->get(termPlan(['fields' => $fields]));

    expect($terms[0])->toBeInstanceOf(\WP_Term::class)->term_id->toBe(1);
})->with(['all', 'all_with_object_id']);

it('primes the term meta only when the query asks for it', function (bool $update, array $calls) {
    termResults($this, [[termHit(4), termHit(7)]])->get(termPlan(['updateMetaCache' => $update]));

    expect(wpCalls('wp_lazyload_term_meta'))->toBe($calls);
})->with([
    'asked' => [true, [[[4, 7]]]],
    'not asked' => [false, []],
]);

it('orders the terms as the list given, those outside it first', function (bool $desc, array $expected) {
    $plan = termPlan(['fields' => 'ids', 'listOrder' => ['field' => 'term_id', 'values' => [3, 1, 3], 'desc' => $desc]]);

    expect(termResults($this, [[termHit(1), termHit(2), termHit(3)]])->get($plan))->toBe($expected);
})->with([
    'ascending' => [false, [2, 3, 1]],
    'descending' => [true, [1, 3, 2]],
]);

it('orders on the slugs of a list', function () {
    $plan = termPlan(['fields' => 'ids', 'listOrder' => ['field' => 'slug', 'values' => ['term-2', 'term-1'], 'desc' => false]]);

    expect(termResults($this, [[termHit(1), termHit(2)]])->get($plan))->toBe([2, 1]);
});

it('pages on the order of the list when WordPress pages in SQL', function () {
    $plan = termPlan(['fields' => 'ids', 'limited' => true, 'number' => 2, 'offset' => 1, 'listOrder' => ['field' => 'term_id', 'values' => [3, 2, 1], 'desc' => false]]);
    $results = termResults($this, [[termHit(1), termHit(2), termHit(3)]], $searches);

    expect($results->get($plan))->toBe([2, 1])
        ->and($searches[0]['params']['offset'])->toBe(0)
        ->and($searches[0]['params']['limit'])->toBe(10000);
});

it('keeps the descendants WordPress finds for child_of', function () {
    wpStub('_get_term_hierarchy', [1 => [2]]);
    wpStub('_get_term_children', fn (int $parent, array $terms) => array_values(array_filter($terms, fn ($term) => $term->parent === $parent)));
    $plan = termPlan(['fields' => 'ids', 'childOf' => 1]);

    expect(termResults($this, [[termHit(1), termHit(2, 1)]])->get($plan))->toBe([2])
        ->and(wpCalls('_get_term_children')[0][0])->toBe(1)
        ->and(wpCalls('_get_term_children')[0][2])->toBe('category');
});

it('returns no term when WordPress cannot walk the descendants', function () {
    wpStub('_get_term_hierarchy', [1 => [2]]);
    wpStub('_get_term_children', new \WP_Error('invalid_taxonomy'));

    expect(termResults($this, [[termHit(2, 1)]])->get(termPlan(['fields' => 'ids', 'childOf' => 1])))->toBe([]);
});

it('does not walk the descendants of a flat taxonomy', function () {
    wpStub('_get_term_hierarchy', []);

    expect(termResults($this, [[termHit(2)]])->get(termPlan(['fields' => 'ids', 'childOf' => 1])))->toBe([2])
        ->and(wpCalls('_get_term_children'))->toBe([]);
});

it('hides an empty term of a hierarchy unless a descendant has posts, keeping the keys', function () {
    $plan = termPlan(['hierarchical' => true, 'hideEmpty' => true]);
    $terms = termResults($this, [[termHit(1, count: 0, treeCount: 0), termHit(2, count: 0, treeCount: 3), termHit(3, count: 2)]])->get($plan);

    expect(array_map(fn ($term) => $term->term_id, $terms))->toBe([1 => 2, 2 => 3]);
});

it('pages a hierarchy in PHP, as WordPress does', function (int $offset, array $expected) {
    $plan = termPlan(['hierarchical' => true, 'number' => 2, 'offset' => $offset]);
    $terms = termResults($this, [[termHit(1), termHit(2), termHit(3)]])->get($plan);

    expect(array_map(fn ($term) => $term->term_id, $terms))->toBe($expected);
})->with([
    'a page' => [1, [1 => 2, 2 => 3]],
    'the first' => [0, [0 => 1, 1 => 2]],
    'past the end' => [3, []],
]);

it('pads the counts of a hierarchy and renumbers the terms', function () {
    wpStub('_pad_term_counts', function (array $terms): void {
        foreach ($terms as $term) {
            $term->count += 10;
        }
    });
    $plan = termPlan(['hierarchical' => true, 'hideEmpty' => true, 'padCounts' => true]);
    $terms = termResults($this, [[termHit(1, count: 0), termHit(2, count: 5)]])->get($plan);

    expect(array_keys($terms))->toBe([0, 1])
        ->and([$terms[0]->count, $terms[1]->count])->toBe([10, 15])
        ->and(wpCalls('_pad_term_counts')[0][1])->toBe('category');
});

it('pads the counts of a page given by Meilisearch, from the counts of the index', function () {
    wpStub('_pad_term_counts', function (array $terms): void {
        foreach ($terms as $term) {
            $term->count += 10;
        }
    });
    $plan = termPlan(['limited' => true, 'number' => 1, 'padCounts' => true, 'taxonomies' => ['category', 'genre']]);
    $terms = termResults($this, [[termHit(1, count: 4)]])->get($plan);

    expect($terms[0]->count)->toBe(24)
        ->and(array_column(wpCalls('_pad_term_counts'), 1))->toBe(['category', 'genre']);
});

it('pads no count when the terms themselves are not returned', function (bool $limited) {
    termResults($this, [[termHit(1)]])->get(termPlan(['fields' => 'ids', 'padCounts' => true, 'limited' => $limited, 'number' => 5]));

    expect(wpCalls('_pad_term_counts'))->toBe([]);
})->with([true, false]);
