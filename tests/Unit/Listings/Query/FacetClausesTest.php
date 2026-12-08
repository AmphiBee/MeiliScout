<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Query;

use Pollora\MeiliScout\Listings\Definition\FacetDefinition;
use Pollora\MeiliScout\Listings\Query\ArrayQuery;
use Pollora\MeiliScout\Listings\Query\FacetClauses;
use Pollora\MeiliScout\Listings\Query\PlanTemplate;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Services\IndexNames;

use function Pollora\MeiliScout\Tests\Unit\Listings\declareListing;
use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\wpUser;

require_once dirname(__DIR__).'/standIns.php';

beforeEach(fn () => freshSite());
afterEach(fn () => forgetSite());

/**
 * @param  array<string, mixed>  $args
 */
function facetOf(array $args): FacetDefinition
{
    return declareListing(['facets' => ['f' => $args + ['param' => 'f']]])->facets[0];
}

function chosen(string ...$values): ListingState
{
    return new ListingState(['f' => array_values($values)]);
}

test('a facet without a selection adds no argument and no filter', function (array $args) {
    $facet = facetOf($args);

    expect(FacetClauses::args($facet, new ListingState))->toBe([])
        ->and(FacetClauses::clause($facet, new ListingState))->toBeNull();
})->with([
    'a list' => [['source' => 'meta:color']],
    'a range' => [['source' => 'meta:price', 'type' => 'range']],
    'a date range' => [['source' => 'date', 'type' => 'range']],
]);

test('a selection becomes WP_Query arguments', function (array $args, array $values, array $expected) {
    expect(FacetClauses::args(facetOf($args), chosen(...$values)))->toBe($expected);
})->with([
    'terms, any of them' => [
        ['source' => 'taxonomy:category'], ['a', 'b'],
        ['tax_query' => [['taxonomy' => 'category', 'field' => 'slug', 'terms' => ['a', 'b'], 'operator' => 'IN', 'include_children' => true]]],
    ],
    'terms, all of them' => [
        ['source' => 'taxonomy:post_tag', 'logic' => 'and'], ['a', 'b'],
        ['tax_query' => [
            ['taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => ['a'], 'operator' => 'IN', 'include_children' => false],
            ['taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => ['b'], 'operator' => 'IN', 'include_children' => false],
        ]],
    ],
    'meta values, any of them' => [
        ['source' => 'meta:color'], ['red', 'blue'],
        ['meta_query' => [['key' => 'color', 'value' => ['red', 'blue'], 'compare' => 'IN']]],
    ],
    'meta values, all of them' => [
        ['source' => 'meta:color', 'logic' => 'and'], ['red', 'blue'],
        ['meta_query' => [['key' => 'color', 'value' => 'red', 'compare' => '='], ['key' => 'color', 'value' => 'blue', 'compare' => '=']]],
    ],
    'a boolean' => [
        ['source' => 'meta:featured', 'type' => 'boolean', 'value' => 'yes'], ['1'],
        ['meta_query' => [['key' => 'featured', 'value' => 'yes', 'compare' => '=']]],
    ],
    'years' => [
        ['source' => 'date:modified'], ['2023', '2024'],
        ['date_query' => [['relation' => 'OR', ['year' => 2023, 'column' => 'post_modified'], ['year' => 2024, 'column' => 'post_modified']]]],
    ],
]);

test('a range\'s bounds become numeric meta comparisons', function (array $range, array $expected) {
    $facet = facetOf(['source' => 'meta:price', 'type' => 'range', 'decimals' => 2]);

    expect(FacetClauses::args($facet, new ListingState([], ['f' => $range])))->toBe(['meta_query' => array_map(
        fn (array $bound): array => ['key' => 'price', 'value' => $bound[0], 'compare' => $bound[1], 'type' => 'DECIMAL(20,2)'],
        $expected,
    )]);
})->with([
    'both' => [['min' => 1.5, 'max' => 9.0], [[1.5, '>='], [9.0, '<=']]],
    'the lower one' => [['min' => 1.5], [[1.5, '>=']]],
    'the upper one' => [['max' => 9.0], [[9.0, '<=']]],
]);

test('a date range becomes an inclusive date query on its column', function () {
    $facet = facetOf(['source' => 'date', 'type' => 'range']);
    $day = (float) gmmktime(0, 0, 0, 3, 5, 2024);

    expect(FacetClauses::args($facet, new ListingState([], ['f' => ['min' => $day]])))
        ->toBe(['date_query' => [['after' => '2024-03-05', 'inclusive' => true, 'column' => 'post_date']]])
        ->and(FacetClauses::args($facet, new ListingState([], ['f' => ['max' => $day]]))['date_query'][0])
        ->toBe(['before' => '2024-03-05', 'inclusive' => true, 'column' => 'post_date']);
});

test('authors are filtered by the id behind their slug, 0 for an unknown one', function () {
    wpStub('get_user_by', fn ($field, $slug) => $field === 'slug' && $slug === 'amy' ? wpUser(3, 'amy', 'Amy') : false);
    $facet = facetOf(['source' => 'author']);

    expect(FacetClauses::args($facet, chosen('amy', 'nobody')))->toBe(['author__in' => [3, 0]])
        ->and(FacetClauses::value($facet, 'amy'))->toBe('post_author IN [3]')
        ->and(FacetClauses::authorId('nobody'))->toBe(0);
});

test('several values are joined by the facet\'s logic, from the clauses already written', function (string $logic, string $expected) {
    $facet = facetOf(['source' => 'meta:color', 'logic' => $logic]);

    expect(FacetClauses::clause($facet, chosen('red', 'blue'), ['red' => 'R', 'blue' => 'B']))->toBe($expected)
        ->and(FacetClauses::clause($facet, chosen('red'), ['red' => 'R']))->toBe('R');
})->with([
    'or' => ['or', '(R OR B)'],
    'and' => ['and', '(R AND B)'],
]);

test('one bound of a range is a filter of its own, two are joined', function () {
    $facet = facetOf(['source' => 'meta:price', 'type' => 'range']);
    $bounds = FacetClauses::bounds($facet);
    $min = str_replace('{n}', '5', $bounds['min']);
    $max = str_replace('{n}', '8', $bounds['max']);

    expect($bounds['min'])->toContain('{n}')->toContain('price')
        ->and(FacetClauses::clause($facet, new ListingState([], ['f' => ['min' => 5.0]])))->toBe($min)
        ->and(FacetClauses::clause($facet, new ListingState([], ['f' => ['min' => 5.0, 'max' => 8.0]])))->toBe("({$min} AND {$max})");
});

test('a date range\'s bounds are timestamp templates, the upper one filled with the day\'s last second', function () {
    $facet = facetOf(['source' => 'date', 'type' => 'range']);
    $bounds = FacetClauses::bounds($facet);
    $day = gmmktime(0, 0, 0, 3, 5, 2024);

    expect($bounds['min'])->toContain('post_date_ts >= {n}')
        ->and($bounds['max'])->toContain('post_date_ts <= {n}')
        ->and(FacetClauses::clause($facet, new ListingState([], ['f' => ['max' => (float) $day]])))->toContain((string) ($day + 86399));
});

test('the builders read arguments as they would a WP_Query', function () {
    $query = new ArrayQuery(['a' => 1]);
    $query->set('b', 2);

    expect($query->get('a'))->toBe(1)
        ->and($query->get('b'))->toBe(2)
        ->and($query->get('c', 'none'))->toBe('none');
});

test('the template gives the client each value\'s clause and the listing\'s settings', function () {
    $definition = declareListing([
        'transport' => 'fragment',
        'apply' => 'button',
        'per_page' => 9,
        'seo' => ['max_depth' => 1, 'min_results' => 4],
        'facets' => [
            'color' => ['source' => 'meta:color'],
            'price' => ['source' => 'meta:price', 'type' => 'range'],
        ],
    ]);
    $values = ['color' => [['value' => 'red', 'id' => 'red', 'label' => 'Red', 'depth' => 0, 'parent' => '']]];

    $template = PlanTemplate::build($definition, $values, ['facetStats' => ['metas.price' => ['min' => 2, 'max' => 7]]]);

    expect($template)->toMatchArray([
        'version' => PlanTemplate::VERSION, 'listing' => 'news', 'index' => IndexNames::active('posts'), 'apply' => 'button',
        'perPage' => 9, 'defaultSort' => 'date', 'sortParam' => 'sort', 'searchParam' => 'q', 'seo' => ['maxDepth' => 1, 'minResults' => 4],
    ])
        ->and($template['facets'][0]['values']->red['clause'])->toBe(FacetClauses::value($definition->facets[0], 'red'))
        ->and($template['facets'][0])->not->toHaveKeys(['bounds', 'limits'])
        ->and($template['facets'][1]['limits'])->toBe(['min' => 2.0, 'max' => 7.0])
        ->and($template['facets'][1]['bounds'])->toBe(FacetClauses::bounds($definition->facets[1]))
        // A JSON object for the client, even when empty
        ->and(json_encode($template['facets'][1]['values']))->toBe('{}');
});

test('a listing out of search engines tells the client so, and a range without posts has no limits', function () {
    $definition = declareListing(['seo' => false, 'facets' => ['price' => ['source' => 'meta:price', 'type' => 'range']]]);

    $template = PlanTemplate::build($definition, [], []);

    expect($template['seo'])->toBeNull()
        ->and($template['facets'][0]['limits'])->toBeNull();
});

test('no template when a value\'s filter cannot be written', function () {
    $definition = declareListing(['facets' => ['color' => ['source' => 'meta:color']]]);
    $GLOBALS['wp_options']['meiliscout/indexed_meta_keys'] = [];

    expect(PlanTemplate::build($definition, ['color' => [['value' => 'red', 'id' => 'red', 'label' => 'Red', 'depth' => 0, 'parent' => '']]], []))->toBeNull();
});
