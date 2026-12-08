<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Diagnostics;

use Pollora\MeiliScout\Listings\Diagnostics\CountParity;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\State\ListingState;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\listingEngine;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\term;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once dirname(__DIR__).'/Seo/support.php';
require_once __DIR__.'/listingEngine.php';

// The stand-in WP_Query finds nothing: MySQL counts 0 here, so every count Meilisearch gives differs.

const FACETS = [
    'category' => ['source' => 'taxonomy:category'],
    'color' => ['source' => 'meta:color', 'logic' => 'and'],
    'price' => ['source' => 'meta:price', 'type' => 'range'],
];

beforeEach(function () {
    isolate();
    $GLOBALS['terms'] = [3 => term(3, 'news', 'News'), 4 => term(4, 'press', 'Press')];
});
afterEach(fn () => restore());

it('compares the total and each value\'s count with MySQL\'s, ranges aside', function () {
    listingEngine(['taxonomies.category.tree' => ['3' => 4, '4' => 0], 'metas.color' => ['red' => 2]], 6);
    $definition = listing('projects', ['transport' => 'client', 'facets' => FACETS]);

    $parity = CountParity::compare($definition);

    expect($parity)->toMatchArray(['language' => '', 'served' => true, 'reason' => null, 'error' => null, 'total' => ['shown' => 6, 'mysql' => 0]])
        // A value without posts is not compared
        ->and($parity['rows'])->toBe([
            ['facet' => 'category', 'value' => 'news', 'label' => 'News', 'shown' => '4', 'mysql' => '0', 'ok' => false],
            ['facet' => 'color', 'value' => 'red', 'label' => 'red', 'shown' => '2', 'mysql' => '0', 'ok' => false],
        ])
        ->and($parity['diffs'])->toBe(3);
});

it('compares what a value adds to the selection of an OR facet', function () {
    listingEngine(['taxonomies.category.tree' => ['3' => 4, '4' => 2]], 6);
    $definition = listing('projects', ['transport' => 'client', 'facets' => FACETS]);

    $rows = CountParity::compare($definition, state: new ListingState(['category' => ['news']]))['rows'];

    expect(array_column($rows, 'mysql', 'value'))->toBe(['news' => '0', 'press' => '+0'])
        ->and(array_column($rows, 'shown', 'value'))->toBe(['news' => '4', 'press' => '+2']);
});

it('finds no difference where both count the same', function () {
    listingEngine(['taxonomies.category.tree' => ['3' => 0]], 0);
    $definition = listing('projects', ['transport' => 'client', 'facets' => FACETS]);

    // A selected value is compared even without posts
    $parity = CountParity::compare($definition, state: new ListingState(['category' => ['news']]));

    expect($parity['rows'])->toBe([['facet' => 'category', 'value' => 'news', 'label' => 'News', 'shown' => '0', 'mysql' => '0', 'ok' => true]])
        ->and($parity['diffs'])->toBe(0);
});

it('compares the first thirty values of a facet', function () {
    listingEngine(['metas.color' => array_fill_keys(array_map(fn (int $n): string => "c{$n}", range(1, 40)), 1)]);
    $definition = listing('projects', ['transport' => 'client', 'facets' => FACETS]);

    expect(CountParity::compare($definition)['rows'])->toHaveCount(CountParity::VALUES);
});

it('says the posts did not come from Meilisearch, where MySQL would be compared with itself', function () {
    listingEngine([]);
    $definition = listing('projects', ['facets' => FACETS]);

    expect(CountParity::compare($definition))->toMatchArray(['served' => false, 'reason' => null, 'error' => null, 'diffs' => 0]);
});

it('reports why the facets could not be counted', function () {
    $definition = listing('projects', ['facets' => FACETS]);

    expect(CountParity::compare($definition))->toMatchArray(['error' => 'unreachable', 'rows' => []]);
});

it('compares in the language asked', function () {
    listingEngine([]);
    $languages = new TwoLanguages;
    Languages::use($languages);
    $definition = listing('projects', ['facets' => FACETS]);

    expect(CountParity::compare($definition, 'en')['language'])->toBe('en')
        ->and($languages->now)->toBe('fr');
});
