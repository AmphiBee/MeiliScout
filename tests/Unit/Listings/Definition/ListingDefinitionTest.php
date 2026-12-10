<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Definition;

use Pollora\MeiliScout\Fields\FieldRegistry;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Definition\InvalidListing;
use Pollora\MeiliScout\Listings\Definition\ListingDefinition;

use function Pollora\MeiliScout\Tests\Unit\Listings\declareListing;
use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;

require_once dirname(__DIR__).'/standIns.php';

beforeEach(function () {
    freshSite();
    FieldRegistry::flush(true);
});
afterEach(function () {
    forgetSite();
    FieldRegistry::flush(true);
});

/**
 * @return list<string>
 */
function listingErrors(array $args, string $id = 'news'): array
{
    try {
        ListingDefinition::fromArray($id, $args + ['post_types' => ['post']]);
    } catch (InvalidListing $e) {
        return $e->errors;
    }

    return [];
}

test('a listing given its post types has defaults for the rest', function () {
    $definition = declareListing();

    expect($definition->perPage)->toBe(12)
        ->and($definition->transport)->toBe('fragment')
        ->and($definition->apply)->toBe('instant')
        ->and($definition->personalised)->toBeFalse()
        ->and($definition->sorts)->toBe(['date' => ['label' => 'Newest first', 'orderby' => 'date', 'order' => 'DESC']])
        ->and($definition->defaultSort)->toBe('date')
        ->and($definition->sortParam)->toBe('sort')
        ->and($definition->searchParam)->toBe('q')
        ->and($definition->route)->toBe([])
        ->and($definition->seo)->toBeTrue()
        ->and($definition->seoMaxDepth)->toBe(2)
        ->and($definition->seoMinResults)->toBe(3);
});

test('a listing that cannot be served is refused with the reason', function (array $args, string $error) {
    expect(listingErrors($args))->toBe([$error]);
})->with([
    'no post type' => [['post_types' => []], 'post_types is required.'],
    'an unindexed post type' => [['post_types' => ['product']], 'The post type "product" is not indexed (Content › Post types).'],
    'a base that is no query' => [['base' => ['meta_query' => 'x']], 'base.meta_query must be an array.'],
    'an unknown transport' => [['transport' => 'pigeon'], 'transport must be one of fragment, client, page.'],
    'an unknown apply' => [['apply' => 'later'], 'apply must be instant or button.'],
    'a default sort that is none' => [['default_sort' => 'price'], 'default_sort "price" is not one of the sorts.'],
    'a parameter used twice' => [['facets' => ['sort' => ['source' => 'meta:color']]], 'The parameter "sort" is used twice.'],
    'a reserved parameter' => [['search_param' => 'paged'], 'The parameter "paged" is reserved (WordPress, WooCommerce or page caches read it).'],
    'an unindexed public meta' => [['public_metas' => ['secret']], 'The public meta key "secret" is not indexed.'],
    'a card that is nothing' => [['card' => 12], 'card must be a callable, a template part name, blade:<view>, twig:<template> or a CardRenderer.'],
    'an empty client card' => [['client_card' => ''], 'client_card must be the markup of a card, bound to context.hit.'],
]);

test('a sort listings cannot serve is refused', function (array $sort, string $error) {
    expect(listingErrors(['sorts' => ['date' => ['orderby' => 'date'], 'x' => $sort]]))->toBe([$error]);
})->with([
    'a random order' => [['orderby' => 'rand'], 'The sort "x" orders by "rand", which listings cannot sort on.'],
    'a meta order without its key' => [['orderby' => 'meta_value_num'], 'The sort "x" needs a meta_key.'],
]);

test('a sort\'s order is ascending only when asked, and its label its key by default', function (array $sort, string $order) {
    $definition = declareListing(['sorts' => ['t' => $sort]]);

    expect($definition->sorts['t'])->toBe(['label' => 't', 'orderby' => 'title', 'order' => $order])
        ->and($definition->defaultSort)->toBe('t');
})->with([
    'asc' => [['orderby' => 'title', 'order' => 'asc'], 'ASC'],
    'anything else' => [['orderby' => 'title', 'order' => 'up'], 'DESC'],
    'nothing' => [['orderby' => 'title'], 'DESC'],
]);

test('a facet that cannot be served is refused with the reason, and left out', function (array $facet, string $error) {
    expect(listingErrors(['facets' => ['f' => $facet]]))->toBe([$error]);
})->with([
    'no source' => [[], 'The facet "f" needs a source: taxonomy:<name>, meta:<key>, author or date.'],
    'a source without a name' => [['source' => 'meta'], 'The facet "f" needs a source: taxonomy:<name>, meta:<key>, author or date.'],
    'an unknown source' => [['source' => 'user:role'], 'The facet "f" needs a source: taxonomy:<name>, meta:<key>, author or date.'],
    'a missing taxonomy' => [['source' => 'taxonomy:genre'], 'The facet "f" reads the taxonomy "genre", which does not exist.'],
    'an unindexed meta' => [['source' => 'meta:secret'], 'The facet "f" reads the meta key "secret", which is not indexed (Content › Meta keys).'],
    'an unknown type' => [['source' => 'meta:color', 'type' => 'slider'], 'The facet "f" has an unknown type "slider".'],
    'a boolean term' => [['source' => 'taxonomy:category', 'type' => 'boolean'], 'The facet "f": ranges and booleans read a meta key (a range may also read the date).'],
    'a range of authors' => [['source' => 'author', 'type' => 'range'], 'The facet "f": ranges and booleans read a meta key (a range may also read the date).'],
    'an unknown logic' => [['source' => 'meta:color', 'logic' => 'xor'], 'The facet "f": logic must be or or and.'],
    'an unknown display' => [['source' => 'meta:color', 'display' => 'cloud'], 'The facet "f": display must be list or chips.'],
    'chips of a range' => [['source' => 'meta:price', 'type' => 'range', 'display' => 'chips'], 'The facet "f": a range has no values to show as chips.'],
    'a search in a boolean' => [['source' => 'meta:featured', 'type' => 'boolean', 'search' => true], 'The facet "f": only a list has values to search.'],
    'all of two authors' => [['source' => 'author', 'logic' => 'and'], 'The facet "f": a post has one author, its values combine with or.'],
    'all of two years' => [['source' => 'date', 'logic' => 'and'], 'The facet "f": a post has one date, its years combine with or.'],
]);

test('a facet key holds no capital or space', function () {
    expect(listingErrors(['facets' => ['My Colour' => ['source' => 'meta:color']]]))
        ->toBe(['The facet key "My Colour" may only hold lowercase letters, digits and _.']);
});

test('an id holds no capital or space', function () {
    expect(listingErrors([], 'My List'))->toBe(['The id may only hold lowercase letters, digits, - and _.']);
});

test('facets in the path must be taxonomy lists with readable, distinct prefixes on a route', function (array $facets, array $route, string $error) {
    expect(listingErrors(['facets' => $facets, 'route' => $route]))->toContain($error);
})->with([
    'a meta facet' => [['c' => ['source' => 'meta:color', 'path' => true]], ['page' => 5], 'The facet "c": only a taxonomy list may go in the path.'],
    'a prefix with a double dash' => [['c' => ['source' => 'taxonomy:category', 'path' => 'a--b']], ['page' => 5], 'The facet "c": its path prefix may only hold lowercase letters, digits and single dashes.'],
    'one prefix starting another' => [
        ['c' => ['source' => 'taxonomy:category', 'path' => 'type'], 't' => ['source' => 'taxonomy:post_tag', 'path' => 'type-de']],
        ['page' => 5],
        'The path prefixes of "c" and "t" cannot be told apart.',
    ],
    'the same prefix in another language' => [
        ['c' => ['source' => 'taxonomy:category', 'path' => 'kind'], 't' => ['source' => 'taxonomy:post_tag', 'path' => ['en' => 'tag', 'fr' => 'kind']]],
        ['page' => 5],
        'The path prefixes of "c" and "t" cannot be told apart.',
    ],
    'no route' => [['c' => ['source' => 'taxonomy:category', 'path' => true]], [], 'Facets in the path need a route: the page their segments follow.'],
]);

test('a path is the parameter name, a name of its own, or one per language', function (mixed $path, ?string $prefix, array $all) {
    $facet = declareListing(['route' => ['page' => 5], 'facets' => ['c' => ['source' => 'taxonomy:category', 'param' => 'cat', 'path' => $path]]])->facets[0];

    expect($facet->path)->toBe($prefix)
        ->and($facet->inPath())->toBe($prefix !== null)
        ->and($facet->prefixes())->toBe($all);
})->with([
    'none' => [false, null, []],
    'true' => [true, 'cat', ['cat']],
    'a name' => ['kind', 'kind', ['kind']],
    'by language' => [['en' => 'kind', 'fr' => 'genre'], 'kind', ['kind', 'genre']],
]);

test('the route is a page, else a post, else an archive', function (array $given, array $route) {
    expect(declareListing(['route' => $given])->route)->toBe($route);
})->with([
    'a page' => [['page' => '5', 'post' => 6], ['page' => 5]],
    'a post' => [['post' => '6', 'archive' => 'post'], ['post' => 6]],
    'an archive' => [['archive' => 'post'], ['archive' => 'post']],
]);

test('search engine settings are kept within their floor', function () {
    $definition = declareListing(['seo' => ['max_depth' => -1, 'min_results' => 0]]);

    expect($definition->seo)->toBeTrue()
        ->and($definition->seoMaxDepth)->toBe(0)
        ->and($definition->seoMinResults)->toBe(1)
        ->and(declareListing(['seo' => false])->seo)->toBeFalse();
});

test('numbers out of range are brought back', function () {
    $definition = declareListing(['per_page' => 0, 'facets' => ['amount' => ['source' => 'meta:price', 'limit' => -3, 'decimals' => 12]]]);

    expect($definition->perPage)->toBe(1)
        ->and($definition->facets[0]->limit)->toBe(0)
        ->and($definition->facets[0]->decimals)->toBe(6)
        ->and($definition->facets[0]->numericType())->toBe('DECIMAL(20,6)');
});

test('a facet is named after what it reads', function (array $facet, string $label, string $field) {
    $built = declareListing(['facets' => ['f' => $facet]])->facet('f');

    expect($built->label)->toBe($label)->and($built->countField())->toBe($field);
})->with([
    'a taxonomy' => [['source' => 'taxonomy:category'], 'Category', 'taxonomies.category.tree'],
    'a flat taxonomy' => [['source' => 'taxonomy:post_tag'], 'Tag', 'taxonomies.post_tag.term_id'],
    'authors' => [['source' => 'author'], 'Author', 'post_author'],
    'years' => [['source' => 'date'], 'Year', 'date_parts.post_date.year'],
    'years of modification' => [['source' => 'date:modified'], 'Year modified', 'date_parts.post_modified.year'],
    'a date range' => [['source' => 'date:published', 'type' => 'range'], 'Date', 'post_date_ts'],
    'a modification range' => [['source' => 'date:modified', 'type' => 'range'], 'Date modified', 'post_modified_ts'],
    'a meta' => [['source' => 'meta:color'], 'f', 'metas.color'],
    'a label of its own' => [['source' => 'meta:color', 'label' => 'Shade'], 'Shade', 'metas.color'],
]);

test('a meta facet takes the short name a plugin gave the field', function () {
    FieldRegistry::declare('color', ['label' => 'Product details › Colour']);

    expect(declareListing(['facets' => ['f' => ['source' => 'meta:color']]])->facets[0]->label)->toBe('Colour');
});

test('an author facet keyed "author" takes a parameter WordPress does not read', function (string $label, string $param) {
    $wp = new \WP;
    $wp->public_query_vars = ['author', 'name'];
    $GLOBALS['wp'] = $wp;

    $facet = declareListing(['facets' => ['author' => ['source' => 'author', 'label' => $label]]])->facets[0];

    expect($facet->param)->toBe($param);
})->with([
    'from its title' => ['Written by', 'written-by'],
    'when the title is read too' => ['Name', 'author_'],
    'when the title gives nothing' => ['!!', 'author_'],
]);

test('only lists that combine with or, and ranges, ignore their own selection', function (array $facet, bool $disjunctive) {
    expect(declareListing(['facets' => ['f' => $facet]])->facets[0]->isDisjunctive())->toBe($disjunctive);
})->with([
    'or' => [['source' => 'meta:color'], true],
    'and' => [['source' => 'meta:color', 'logic' => 'and'], false],
    'a range' => [['source' => 'meta:price', 'type' => 'range', 'logic' => 'and'], true],
    'a boolean' => [['source' => 'meta:featured', 'type' => 'boolean'], false],
]);

test('an unknown facet key is no facet', function () {
    expect(declareListing()->facet('nope'))->toBeNull();
});

test('the registry validates once, until the listing is declared again', function () {
    DefinitionRegistry::declare('a', ['post_types' => ['post']]);
    $first = DefinitionRegistry::get('a');

    expect(DefinitionRegistry::get('a'))->toBe($first)
        ->and(DefinitionRegistry::has('a'))->toBeTrue();

    DefinitionRegistry::declare('a', ['post_types' => ['post'], 'per_page' => 3]);

    expect(DefinitionRegistry::get('a')->perPage)->toBe(3);

    DefinitionRegistry::remove('a');

    expect(DefinitionRegistry::has('a'))->toBeFalse()
        ->and(DefinitionRegistry::ids())->toBe([])
        ->and(fn () => DefinitionRegistry::get('a'))->toThrow(\OutOfBoundsException::class, 'no listing "a" is declared');
});

test('the registry keeps a refusal and reports every listing\'s errors', function () {
    DefinitionRegistry::declare('good', ['post_types' => ['post']]);
    DefinitionRegistry::declare('bad', ['post_types' => []]);

    expect(DefinitionRegistry::errors())->toBe(['good' => [], 'bad' => ['post_types is required.']]);

    try {
        DefinitionRegistry::get('bad');
    } catch (InvalidListing $first) {
    }

    expect(fn () => DefinitionRegistry::get('bad'))->toThrow($first::class, 'MeiliScout listing "bad": post_types is required.')
        ->and($first->listing)->toBe('bad');
});
