<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Render;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Render\Store;
use Pollora\MeiliScout\Listings\State\ListingState;

require_once __DIR__.'/support.php';

/*
 * The store's derived values are registered once per process (a static in
 * Store::derived()), so they are taken when this file loads, before any test
 * can have asked for them. What they read is stubbed by each test.
 */
(function (): void {
    $calls = $GLOBALS['wp_calls'] ?? [];
    $GLOBALS['wp_calls'] = [];
    \Closure::bind(fn () => self::derived(), null, Store::class)();
    $GLOBALS['render_derived'] = $GLOBALS['wp_calls']['wp_interactivity_state'][0][1] ?? [];
    $GLOBALS['wp_calls'] = $calls;
})();

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

/** The listing Store::add() sends to the client. */
function added(?ListingState $state = null, array $args = [], array $facets = [], int $total = 0, ?array $template = null): array
{
    $result = listingResult(definition($args), $state, $facets, [], $total, template: $template);
    Store::add($result, BASE);
    $calls = wpCalls('wp_interactivity_state');

    expect($calls[0][0])->toBe('meiliscout/listing');

    return $calls[0][1];
}

/** A derived value of a listing, in a directive's context. */
function derived(string $name, array $listing, array $context = []): mixed
{
    wpStub('wp_interactivity_get_context', $context + ['listing' => 'projects']);
    wpStub('wp_interactivity_state', [
        'listings' => ['projects' => $listing],
        'i18n' => [
            'more' => 'More', 'apply' => 'Go', 'remove' => 'Remove %s', 'facetValue' => '%1$s: %2$s',
            'see' => ['zero' => 'See none', 'one' => 'See %d', 'many' => 'See all %d'],
            'total' => ['zero' => 'None', 'one' => '%d result', 'many' => '%d results'],
            'results' => 'Results', 'resultsPage' => 'Page %1$d of %2$d',
        ],
    ]);

    return $GLOBALS['render_derived'][$name]();
}

it('sends the state of the listing as the URL asked for it', function () {
    $state = new ListingState(['color' => ['red']], ['price' => ['min' => 10.0]], 'title', 2, 'oak');
    $listing = added($state, total: 20, facets: ['color' => ['options' => [], 'stats' => null], 'price' => ['options' => [], 'stats' => ['min' => 1.0, 'max' => 50.0]]])['listings']['projects'];

    expect((array) $listing['values'])->toBe(['color' => ['red']])
        ->and((array) $listing['ranges'])->toBe(['price' => ['min' => 10.0]])
        ->and($listing['sort'])->toBe('title')
        ->and($listing['search'])->toBe('oak')
        ->and($listing['page'])->toBe(2)
        ->and($listing['total'])->toBe(20)
        ->and($listing['pages'])->toBe(4)
        ->and($listing['base'])->toBe(BASE)
        ->and($listing['url'])->toStartWith(BASE.'page/2/?')
        ->and($listing['renderedUrl'])->toBe($listing['url'])
        ->and($listing['shownUrl'])->toBe($listing['url'])
        ->and($listing['facets']['price']['min'])->toBe('10')
        ->and($listing['facets']['price']['max'])->toBe('')
        ->and($listing['facets']['price']['stats'])->toBe(['min' => 1.0, 'max' => 50.0])
        ->and($listing['facets']['price']['expanded'])->toBeFalse()
        ->and(array_column($listing['pageLinks'], 'key'))->toBe(['previous-1', 'number-1', 'number-2', 'number-3', 'number-4', 'next-3'])
        ->and($listing['pageLinks'][5]['url'])->toStartWith(BASE.'page/3/?')
        ->and($listing['endpoints'])->toBe([
            'fragment' => 'https://example.test/wp-json/meiliscout/v1/listings/projects/fragment',
            'token' => 'https://example.test/wp-json/meiliscout/v1/listings/projects/token',
        ]);
});

it('takes the default sort, and no token without a template to replay', function () {
    $listing = added(args: ['default_sort' => 'title'])['listings']['projects'];

    expect($listing['sort'])->toBe('title')
        ->and($listing['transport'])->toBe('page')
        ->and($listing['token'])->toBeNull()
        ->and($listing['host'])->toBeNull()
        ->and($listing['nonce'])->toBeNull()
        ->and(wpCalls('wp_create_nonce'))->toBe([]);
});

it('gives a nonce only to a signed-in visitor of a personalised listing', function (bool $personalised, bool $loggedIn, ?string $nonce) {
    $GLOBALS['logged_in'] = $loggedIn;
    wpStub('wp_create_nonce', fn (string $action): string => "nonce-{$action}");

    expect(added(args: ['personalised' => $personalised])['listings']['projects']['nonce'])->toBe($nonce);
})->with([[true, true, 'nonce-wp_rest'], [true, false, null], [false, true, null]]);

it('asks the endpoints in the page\'s language', function () {
    Languages::use(language('fr'));
    wpStub('add_query_arg', fn (string $key, string $value, string $url): string => "{$url}?{$key}={$value}");

    expect(added()['listings']['projects']['endpoints']['token'])->toEndWith('/projects/token?lang=fr');
});

it('links the values that lead to an indexable view, and no other', function () {
    $facets = [
        'category' => ['options' => [['value' => 'news', 'label' => 'News', 'count' => 9, 'selected' => false, 'depth' => 0]]],
        'color' => ['options' => [['value' => 'red', 'label' => 'Red', 'count' => 9, 'selected' => false, 'depth' => 0]]],
    ];
    $listing = added(facets: $facets, args: ['route' => ['page' => 3], 'facets' => [
        'category' => ['source' => 'taxonomy:category', 'path' => 'cat'],
        'color' => ['source' => 'meta:color'],
    ]])['listings']['projects'];

    expect($listing['facets']['category']['options'][0]['url'])->toBe(BASE.'cat-news/')
        ->and($listing['facets']['color']['options'][0]['url'])->toBeNull();
});

it('marks the pagination: no link on the current page nor on the dots, which are hidden', function () {
    $links = Store::pageLinks([
        ['kind' => 'number', 'page' => 1, 'current' => true],
        ['kind' => 'dots', 'page' => 0, 'current' => false],
        ['kind' => 'number', 'page' => 9, 'current' => false],
    ], fn (int $page): string => "u{$page}");

    expect($links)->toBe([
        ['key' => 'number-1', 'label' => '1', 'url' => null, 'current' => 'page', 'hidden' => null, 'className' => 'meiliscout-pagination__link meiliscout-pagination__number'],
        ['key' => 'dots-1', 'label' => '…', 'url' => null, 'current' => null, 'hidden' => 'true', 'className' => 'meiliscout-pagination__link meiliscout-pagination__dots'],
        ['key' => 'number-9', 'label' => '9', 'url' => 'u9', 'current' => null, 'hidden' => null, 'className' => 'meiliscout-pagination__link meiliscout-pagination__number'],
    ]);
});

it('writes a range', function (string $min, string $max, string $label) {
    expect(Store::rangeLabel($min, $max))->toBe($label);
})->with([['1', '5', '1 – 5'], ['1', '', '≥ 1'], ['', '5', '≤ 5']]);

it('counts the filters: each value, each range and the search', function () {
    $listing = ['values' => (object) ['color' => ['red', 'blue']], 'ranges' => (object) ['price' => ['min' => 1]], 'search' => 'oak'];

    expect(derived('filterCount', $listing))->toBe(4)
        ->and(derived('filterCountLabel', $listing))->toBe('(4)')
        ->and(derived('filterCount', ['search' => '']))->toBe(0)
        ->and(derived('filterCountLabel', []))->toBe('(0)')
        ->and(derived('hasFilters', $listing))->toBeTrue();
});

it('knows when anything is filtered', function (array $listing, bool $filtered) {
    expect(derived('hasFilters', $listing))->toBe($filtered);
})->with([
    'nothing' => [['values' => ['color' => []], 'ranges' => [], 'search' => ''], false],
    'a value' => [['values' => ['color' => ['red']]], true],
    'a range' => [['ranges' => ['price' => ['max' => 2]]], true],
    'a search' => [['search' => 'x'], true],
]);

it('names each active filter and how to remove it', function () {
    $listing = [
        'values' => ['color' => ['red', 'unknown']],
        'ranges' => ['price' => ['min' => 1], 'when' => ['min' => 1]],
        'facets' => ['price' => ['min' => '10', 'max' => '20'], 'when' => ['min' => '2026-03-01', 'max' => '']],
        'search' => 'oak',
        'template' => ['facets' => [
            ['key' => 'color', 'values' => ['red' => ['label' => 'Red']]],
            ['key' => 'price', 'label' => 'Price', 'values' => []],
            ['key' => 'when', 'date' => true, 'values' => []],
        ]],
    ];

    expect(derived('activeFilters', $listing))->toBe([
        ['id' => 'color:red', 'facet' => 'color', 'value' => 'red', 'label' => 'Red', 'removeLabel' => 'Remove Red'],
        ['id' => 'color:unknown', 'facet' => 'color', 'value' => 'unknown', 'label' => 'unknown', 'removeLabel' => 'Remove unknown'],
        ['id' => 'price:range', 'facet' => 'price', 'value' => '', 'label' => 'Price: 10 – 20', 'removeLabel' => 'Remove Price: 10 – 20'],
        ['id' => 'when:range', 'facet' => 'when', 'value' => '', 'label' => 'when: ≥ 1 March 2026', 'removeLabel' => 'Remove when: ≥ 1 March 2026'],
        ['id' => 'search', 'facet' => '', 'value' => '', 'label' => '« oak »', 'removeLabel' => 'Remove « oak »'],
    ])->and(derived('activeFilters', []))->toBe([]);
});

it('counts the results in words', function (int $total, string $label, string $see) {
    expect(derived('totalLabel', ['total' => $total]))->toBe($label)
        ->and(derived('seeLabel', ['total' => $total]))->toBe($see);
})->with([[0, 'None', 'See none'], [1, '1 result', 'See 1'], [4, '4 results', 'See all 4']]);

it('names the results after their page when there are several', function () {
    expect(derived('resultsLabel', ['page' => 2, 'pages' => 3]))->toBe('Page 2 of 3')
        ->and(derived('resultsLabel', ['pages' => 1]))->toBe('Results');
});

it('hides a value without results unless it is selected', function (array $option, bool $hidden) {
    expect(derived('optionHidden', [], ['option' => $option]))->toBe($hidden);
})->with([
    [['count' => 0, 'selected' => false], true],
    [['count' => 0, 'selected' => true], false],
    [['count' => 3, 'selected' => false], false],
]);

it('reads the facet of the context', function () {
    $listing = [
        'facets' => [
            'price' => ['options' => [['value' => 'a']], 'min' => '2', 'max' => '8', 'stats' => ['min' => 1, 'max' => 9]],
            'when' => ['stats' => ['min' => 0, 'max' => 86400]],
            'color' => [],
        ],
        'template' => ['facets' => [['key' => 'price'], ['key' => 'when', 'date' => true]]],
    ];

    expect(derived('options', $listing, ['facet' => 'price']))->toBe([['value' => 'a']])
        ->and(derived('options', $listing, ['facet' => 'nope']))->toBe([])
        ->and(derived('rangeMin', $listing, ['facet' => 'price']))->toBe('2')
        ->and(derived('rangeMax', $listing, ['facet' => 'price']))->toBe('8')
        ->and(derived('rangeMinLimit', $listing, ['facet' => 'price']))->toBe('1')
        ->and(derived('rangeMaxLimit', $listing, ['facet' => 'price']))->toBe('9')
        ->and(derived('rangeMinLimit', $listing, ['facet' => 'when']))->toBe('1970-01-01')
        ->and(derived('rangeMaxLimit', $listing, ['facet' => 'when']))->toBe('1970-01-02')
        ->and(derived('rangeMaxLimit', $listing, ['facet' => 'color']))->toBe('');
});

it('gives the first render what the page without JavaScript shows', function () {
    $listing = ['search' => 'oak', 'hits' => [['id' => 1]], 'pageLinks' => [['key' => 'number-1']]];

    expect(derived('search', $listing))->toBe('oak')
        ->and(derived('hits', $listing))->toBe([['id' => 1]])
        ->and(derived('hasHits', $listing))->toBeTrue()
        ->and(derived('hasHits', ['hits' => []]))->toBeFalse()
        ->and(derived('pageLinks', $listing))->toBe([['key' => 'number-1']])
        ->and(derived('moreLabel', $listing))->toBe('More')
        ->and(derived('applyLabel', $listing))->toBe('Go')
        ->and(derived('hasOverflow', $listing))->toBeFalse()
        ->and(derived('expanded', $listing))->toBeFalse()
        ->and(derived('noMatch', $listing))->toBeFalse()
        ->and(derived('facetSearchHidden', $listing))->toBeTrue()
        ->and(derived('facetQuery', $listing))->toBe('')
        ->and(derived('linkTabindex', $listing))->toBeNull();
});
