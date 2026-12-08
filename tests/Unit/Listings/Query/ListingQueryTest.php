<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Query;

use Meilisearch\Client;
use Meilisearch\Contracts\SearchQuery;
use Pollora\MeiliScout\Listings\Query\ListingQuery;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Services\IndexNames;

use function Pollora\MeiliScout\Tests\Unit\Listings\declareListing;
use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\useClient;
use function Pollora\MeiliScout\Tests\Unit\Listings\wpTerm;
use function Pollora\MeiliScout\Tests\Unit\Listings\wpUser;

require_once dirname(__DIR__).'/standIns.php';

beforeEach(fn () => freshSite());
afterEach(fn () => forgetSite());

/**
 * A Meilisearch answering a multi-search with these results, keeping what was asked.
 *
 * @param  list<array<string, mixed>>|\Throwable  $results
 */
function searching($test, array|\Throwable $results, ?\ArrayObject $asked = null): void
{
    $client = (fn () => $this->createStub(Client::class))->call($test);
    $client->method('multiSearch')->willReturnCallback(function (array $queries) use ($results, $asked): array {
        foreach ($queries as $query) {
            $asked?->append($query->toArray());
        }
        if ($results instanceof \Throwable) {
            throw $results;
        }

        return ['results' => $results];
    });
    useClient($client);
}

/**
 * The only facet of a listing run against a universe and the counts of the first search.
 *
 * @param  array<string, mixed>  $facet
 * @param  array<int|string, int>  $universe
 * @param  array<int|string, int>  $counts
 * @return array<string, mixed>
 */
function runFacet($test, array $facet, array $universe, array $counts, ?ListingState $state = null, ?string $field = null): array
{
    $definition = declareListing(['facets' => ['f' => $facet]]);
    $field ??= $definition->facets[0]->countField();
    $selected = ($state ??= new ListingState)->valuesOf('f') !== [];
    $answer = ['facetDistribution' => [$field => $counts]];

    // A selected OR list asks twice more: without itself, then what each value adds
    searching($test, [$answer, ...($selected ? [$answer, $answer] : []), ['facetDistribution' => [$field => $universe]]]);

    return ListingQuery::run($definition, $state)->facets['f'];
}

function summary(array $options): array
{
    return array_map(fn (array $o): array => [$o['value'], $o['label'], $o['count'], $o['depth']], $options);
}

test('without a Meilisearch client the posts are still queried, the facets empty and the reason kept', function () {
    $definition = declareListing(['facets' => ['color' => ['source' => 'meta:color']]]);

    $result = ListingQuery::run($definition, new ListingState);

    expect($result->countsError)->toBe('unreachable')
        ->and($result->template)->toBeNull()
        ->and($result->facets)->toBe(['color' => ['options' => [], 'stats' => null]])
        ->and($result->query->query_vars['use_meilisearch'])->toBeTrue()
        ->and($result->query->query_vars['post_type'])->toBe(['post']);
});

test('an index older than the term tree is not searched', function () {
    $definition = declareListing(['facets' => ['color' => ['source' => 'meta:color']]]);
    $asked = new \ArrayObject;
    searching($this, [], $asked);
    $GLOBALS['wp_options'][(new \ReflectionClassConstant(IndexNames::class, 'SCHEMA_OPTION'))->getValue()] = ['posts' => 4];

    $result = ListingQuery::run($definition, new ListingState);

    expect($result->countsError)->toBe('schema_too_old')
        ->and($result->template)->toBeNull()
        ->and($asked->count())->toBe(0);
});

test('a base filter the builders cannot write is named as the reason', function () {
    $definition = declareListing([
        'base' => ['meta_query' => [['key' => 'unknown_key', 'value' => 'x']]],
        'facets' => ['color' => ['source' => 'meta:color']],
    ]);
    searching($this, []);

    $result = ListingQuery::run($definition, new ListingState);

    expect($result->countsError)->toBe('unindexed_meta:unknown_key')
        ->and($result->facets['color']['options'])->toBe([]);
});

test('a failing engine is logged and the listing still served', function () {
    $definition = declareListing(['facets' => ['color' => ['source' => 'meta:color']]]);
    searching($this, new \RuntimeException('index is gone'));
    $log = (string) tempnam(sys_get_temp_dir(), 'ms');
    $previous = ini_set('error_log', $log);

    $result = ListingQuery::run($definition, new ListingState);

    ini_set('error_log', (string) $previous);
    $logged = (string) file_get_contents($log);
    unlink($log);

    expect($result->countsError)->toBe('engine_error')
        ->and($result->query)->not->toBeNull()
        ->and($logged)->toContain('MeiliScout: could not count the facets of a listing: index is gone');
});

test('one multi-search counts the facets then reads the universe', function () {
    $definition = declareListing(['facets' => ['color' => ['source' => 'meta:color']]]);
    $asked = new \ArrayObject;
    searching($this, [], $asked);

    ListingQuery::run($definition, new ListingState(search: 'shop'));

    expect($asked->count())->toBe(2)
        ->and($asked[0]['q'])->toBe('shop')
        ->and($asked[0]['facets'])->toBe(['metas.color'])
        ->and($asked[0]['limit'])->toBe(0)
        ->and($asked[1])->not->toHaveKey('q')
        ->and($asked[1]['facets'])->toBe(['metas.color'])
        ->and($asked[1]['filter'][0])->toContain('post_status');
});

test('meta values come with their labels, in reading order, a value without posts counted zero', function () {
    $facet = runFacet($this, ['source' => 'meta:color', 'labels' => ['g' => 'Émeraude']], ['10' => 4, 'zinc' => 1, 'g' => 2, '9' => 1], ['g' => 2, '10' => 3]);

    expect(summary($facet['options']))->toBe([
        ['9', '9', 0, 0],
        ['10', '10', 3, 0],
        ['g', 'Émeraude', 2, 0],
        ['zinc', 'zinc', 0, 0],
    ])->and($facet['stats'])->toBeNull();
});

test('a selected meta value no post has any more is still offered, and the others say what they add', function () {
    $facet = runFacet($this, ['source' => 'meta:color'], ['red' => 4], ['red' => 3], new ListingState(['f' => ['gone']]));

    expect(array_column($facet['options'], 'value'))->toBe(['gone', 'red'])
        ->and($facet['options'][0]['selected'])->toBeTrue()
        ->and($facet['options'][0]['added'])->toBeNull()
        ->and($facet['options'][1]['selected'])->toBeFalse()
        ->and($facet['options'][1]['added'])->toBe(3)
        ->and($facet['options'][1]['countLabel'])->toBe('+3');
});

test('without a selection no value says what it adds', function () {
    $facet = runFacet($this, ['source' => 'meta:color'], ['red' => 4], ['red' => 4]);

    expect($facet['options'][0]['added'])->toBeNull()
        ->and($facet['options'][0]['countLabel'])->toBe('4');
});

test('values past the facet\'s limit are folded', function () {
    $facet = runFacet($this, ['source' => 'meta:color', 'limit' => 1], ['a' => 1, 'b' => 1], ['a' => 1, 'b' => 1]);

    expect(array_column($facet['options'], 'overflow'))->toBe([false, true]);
});

test('a boolean facet offers one value, the facet\'s label, counted on the value it stands for', function () {
    $facet = runFacet($this, ['source' => 'meta:featured', 'type' => 'boolean', 'value' => 'yes', 'label' => 'Featured'], ['yes' => 2, 'no' => 5], ['yes' => 2, 'no' => 5]);

    expect(summary($facet['options']))->toBe([['1', 'Featured', 2, 0]]);
});

test('years are listed newest first, a selected year without posts included', function () {
    $facet = runFacet($this, ['source' => 'date'], [2019 => 1, 2024 => 2], [2024 => 2], new ListingState(['f' => ['2021']]));

    expect(array_column($facet['options'], 'value'))->toBe(['2024', '2021', '2019'])
        ->and(array_column($facet['options'], 'count'))->toBe([2, 0, 0]);
});

test('a range gives the bounds the posts have, and no values', function (array $answer, ?array $stats) {
    $definition = declareListing(['facets' => ['price' => ['source' => 'meta:price', 'type' => 'range']]]);
    searching($this, [$answer, ['facetDistribution' => ['metas.price' => [10 => 1]]]]);

    expect(ListingQuery::run($definition, new ListingState)->facets['price'])->toBe(['options' => [], 'stats' => $stats]);
})->with([
    'posts with a price' => [['facetStats' => ['metas.price' => ['min' => 10, 'max' => 90]]], ['min' => 10.0, 'max' => 90.0]],
    'none' => [[], null],
]);

test('terms of a tree follow their parent by name, an orphan hanging at the top', function () {
    wpStub('get_terms', [
        wpTerm(3, 'zoo', 'Zoo'),
        wpTerm(2, 'child', 'Child', 3),
        wpTerm(4, 'orphan', 'Caf&eacute;', 99),
        wpTerm(5, 'grand', 'Grand', 2),
    ]);

    $facet = runFacet($this, ['source' => 'taxonomy:category'], [3 => 3, 2 => 2, 4 => 1, 5 => 1], [3 => 3, 2 => 2, 5 => 1]);

    expect(summary($facet['options']))->toBe([
        ['orphan', 'Café', 0, 0],
        ['zoo', 'Zoo', 3, 0],
        ['child', 'Child', 2, 1],
        ['grand', 'Grand', 1, 2],
    ])->and(wpCalls('get_terms')[0][0])->toBe(['taxonomy' => 'category', 'include' => [3, 2, 4, 5], 'hide_empty' => false, 'use_meilisearch' => false]);
});

test('flat terms are listed by name at one level', function () {
    wpStub('get_terms', [wpTerm(3, 'zoo', 'Zoo'), wpTerm(2, 'child', 'Child', 3)]);

    $facet = runFacet($this, ['source' => 'taxonomy:category', 'hierarchy' => 'flat'], [3 => 1, 2 => 1], [3 => 1, 2 => 1]);

    expect(summary($facet['options']))->toBe([['child', 'Child', 1, 0], ['zoo', 'Zoo', 1, 0]]);
});

test('a taxonomy no post uses asks WordPress for no terms', function () {
    $facet = runFacet($this, ['source' => 'taxonomy:category'], [], []);

    expect($facet['options'])->toBe([])
        ->and(wpCalls('get_terms'))->toBe([]);
});

test('terms WordPress cannot read are not offered', function () {
    wpStub('get_terms', new \WP_Error('invalid_taxonomy', 'Invalid taxonomy.'));

    expect(runFacet($this, ['source' => 'taxonomy:category'], [1 => 1], [1 => 1])['options'])->toBe([]);
});

test('authors are listed by decoded name, identified by id in the index', function () {
    wpStub('get_users', [
        wpUser(7, 'zed', 'Zed'),
        wpUser(3, 'amy', 'Amy &amp; co'),
        (object) ['ID' => 9],
    ]);

    $facet = runFacet($this, ['source' => 'author', 'param' => 'writer'], [7 => 1, 3 => 2], [7 => 1, 3 => 2]);

    expect(summary($facet['options']))->toBe([['amy', 'Amy & co', 2, 0], ['zed', 'Zed', 1, 0]])
        ->and(wpCalls('get_users')[0][0])->toBe(['include' => [7, 3], 'fields' => ['ID', 'user_nicename', 'display_name']]);
});

test('the client transport takes its cards and total from the documents, without a WP_Query', function () {
    $GLOBALS['wp_locale'] = (object) ['month' => [], 'month_abbrev' => [], 'weekday' => [], 'weekday_abbrev' => [], 'meridiem' => []];
    $definition = declareListing(['transport' => 'client', 'per_page' => 2]);
    $asked = new \ArrayObject;
    searching($this, [
        [],
        ['hits' => [['ID' => 4, 'post_title' => 'Hello', 'url' => 'https://example.test/hello/']], 'estimatedTotalHits' => 5],
        [],
    ], $asked);

    $result = ListingQuery::run($definition, new ListingState(page: 2));

    expect($result->query)->toBeNull()
        ->and($result->hits)->toHaveCount(1)
        ->and($result->hits[0]['url'])->toBe('https://example.test/hello/')
        ->and($result->total())->toBe(5)
        ->and($result->pages())->toBe(3)
        ->and($result->template['transport'])->toBe('client')
        ->and($asked->count())->toBe(3)
        ->and($asked[1]['limit'])->toBe(2)
        ->and($asked[1]['offset'])->toBe(2);
});

test('the client transport falls back to a WP_Query when the facets cannot be counted', function () {
    $result = ListingQuery::run(declareListing(['transport' => 'client']), new ListingState);

    expect($result->hits)->toBeNull()
        ->and($result->query)->not->toBeNull()
        ->and($result->countsError)->toBe('unreachable');
});

test('a listing reloading the page gets no template for the client', function () {
    searching($this, [[], []]);

    $result = ListingQuery::run(declareListing(['transport' => 'page']), new ListingState);

    expect($result->template)->toBeNull()
        ->and($result->countsError)->toBeNull();
});

test('a result\'s total and pages are the WP_Query\'s when it has one', function () {
    $result = ListingQuery::run(declareListing(), new ListingState);
    $result->query->found_posts = 41;
    $result->query->max_num_pages = 4;

    expect($result->total())->toBe(41)->and($result->pages())->toBe(4);
});

/**
 * @param  array<string, mixed>  $facets
 * @param  array<string, mixed>  $extra
 */
function queried(array $facets, ListingState $state, array $extra = []): array
{
    return ListingQuery::wpQueryArgs(declareListing(['facets' => $facets] + $extra), $state);
}

test('the posts of a state are published, unprotected and asked of Meilisearch', function () {
    expect(queried([], new ListingState(page: 3), ['per_page' => 7]))->toBe([
        'post_type' => ['post'],
        'post_status' => 'publish',
        'has_password' => false,
        'orderby' => 'date',
        'order' => 'DESC',
        'posts_per_page' => 7,
        'paged' => 3,
        'ignore_sticky_posts' => true,
        'use_meilisearch' => true,
    ]);
});

test('the base clauses and every facet\'s are all required, with the search and the chosen sort', function () {
    $args = queried(
        ['color' => ['source' => 'meta:color'], 'tags' => ['source' => 'taxonomy:post_tag']],
        new ListingState(['color' => ['red'], 'tags' => ['a']], [], 'price', 1, 'shop'),
        [
            'base' => ['tax_query' => [['taxonomy' => 'category', 'terms' => [1]]]],
            'sorts' => ['date' => ['orderby' => 'date'], 'price' => ['orderby' => 'meta_value_num', 'meta_key' => 'price', 'order' => 'asc']],
        ],
    );

    expect($args['tax_query']['relation'])->toBe('AND')
        ->and($args['tax_query'][0])->toBe([['taxonomy' => 'category', 'terms' => [1]]])
        ->and($args['tax_query'][1]['taxonomy'])->toBe('post_tag')
        ->and($args['meta_query'])->toBe(['relation' => 'AND', ['key' => 'color', 'value' => ['red'], 'compare' => 'IN']])
        ->and($args['s'])->toBe('shop')
        ->and($args['orderby'])->toBe('meta_value_num')
        ->and($args['order'])->toBe('ASC')
        ->and($args['meta_key'])->toBe('price')
        ->and($args)->not->toHaveKeys(['date_query', 'author__in']);
});

test('two author facets ask for the authors of both', function (array $second, array $authors) {
    $users = ['amy' => wpUser(3, 'amy', 'Amy'), 'zed' => wpUser(7, 'zed', 'Zed')];
    wpStub('get_user_by', fn ($field, $slug) => $users[$slug] ?? false);

    $args = queried(
        ['a' => ['source' => 'author', 'param' => 'a'], 'b' => ['source' => 'author', 'param' => 'b']],
        new ListingState(['a' => ['amy', 'zed'], 'b' => $second]),
    );

    expect($args['author__in'])->toBe($authors);
})->with([
    'one in common' => [['zed'], [7]],
    'none in common matches nobody' => [['nobody'], [0]],
]);

test('an option says what it adds unless it is selected', function () {
    $value = ['value' => 'a', 'label' => 'A', 'depth' => 1];

    expect(ListingQuery::option($value, 3, true, 2))->toBe(['value' => 'a', 'label' => 'A', 'count' => 3, 'selected' => true, 'depth' => 1, 'added' => null, 'countLabel' => '3'])
        ->and(ListingQuery::option($value, 3, false, 0)['countLabel'])->toBe('+0');
});

test('only visible, unselected values past the limit are folded', function (int $limit, array $overflow) {
    $options = array_map(fn (array $o): array => ['count' => $o[0], 'selected' => $o[1]], [[1, false], [0, false], [1, false], [0, true], [1, false]]);

    expect(array_column(ListingQuery::withOverflow($options, $limit), 'overflow'))->toBe($overflow);
})->with([
    'no limit' => [0, [false, false, false, false, false]],
    'two: a hidden value takes no place, a selected one does' => [2, [false, false, false, false, true]],
    'one' => [1, [false, false, true, false, true]],
]);

test('a search\'s parameters reach Meilisearch', function () {
    $query = ListingQuery::searchQuery([
        'indexUid' => 'posts', 'q' => 'shop', 'filter' => 'a = 1', 'facets' => ['x'], 'limit' => -4, 'offset' => -2,
        'sort' => ['post_date:desc'], 'attributesToRetrieve' => ['ID'], 'attributesToCrop' => ['content_text'], 'cropLength' => 0,
    ]);

    expect($query)->toBeInstanceOf(SearchQuery::class)
        ->and($query->toArray())->toBe([
            'indexUid' => 'posts', 'q' => 'shop', 'filter' => ['a = 1'], 'attributesToRetrieve' => ['ID'], 'attributesToCrop' => ['content_text'],
            'cropLength' => 1, 'facets' => ['x'], 'sort' => ['post_date:desc'], 'offset' => 0, 'limit' => 0,
        ]);
});

test('an empty filter is not sent', function () {
    expect(ListingQuery::searchQuery(['indexUid' => 'posts', 'filter' => ''])->toArray())->toBe(['indexUid' => 'posts']);
});
