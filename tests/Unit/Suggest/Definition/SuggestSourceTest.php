<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Definition;

use Pollora\MeiliScout\Suggest\Definition\IndexSource;
use Pollora\MeiliScout\Suggest\Definition\InvalidSuggest;
use Pollora\MeiliScout\Suggest\Definition\SuggestDefinition;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Suggest\Definition\SuggestSource;

use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;

require_once dirname(__DIR__, 2).'/Listings/standIns.php';

beforeEach(fn () => freshSite());
afterEach(fn () => forgetSite());

function definitionErrors(array $args): array
{
    try {
        SuggestDefinition::fromArray('site', $args + ['sources' => ['posts' => ['post_types' => ['post']]]]);
    } catch (InvalidSuggest $e) {
        return $e->errors;
    }

    return [];
}

test('an option of the field with the wrong value is refused with the reason', function (array $args, string $error) {
    expect(definitionErrors($args))->toBe([$error]);
})->with([
    'a search parameter with a space' => [['search_param' => 'my search'], 'search_param must be a query string parameter name.'],
    'an empty results URL' => [['results_url' => ''], 'results_url must be a URL, or left out for the site\'s search page.'],
    'a results URL that is no string' => [['results_url' => 3], 'results_url must be a URL, or left out for the site\'s search page.'],
    'recent that is no boolean' => [['recent' => 'yes'], 'recent must be true or false.'],
    'a meta key that is no string' => [['public_metas' => [['a']]], 'The meta key "array" in public_metas is not indexed (Content › Custom fields).'],
    'an unknown transport' => [['transport' => 'carrier'], 'transport must be one of direct, rest.'],
    'a debounce too long' => [['debounce' => 1001], 'debounce must be a whole number from 0 to 1000.'],
]);

test('a source with the wrong shape is refused with the reason', function (mixed $source, string $error) {
    expect(definitionErrors(['sources' => ['s' => $source]]))->toBe([$error]);
})->with([
    'not an array' => ['posts', 'The source "s" must be an array.'],
    'a label that is no string' => [['post_types' => ['post'], 'label' => 4], 'The source "s": label must be a string.'],
    'an unknown option' => [['post_types' => ['post'], 'order' => 'x'], 'The source "s": unknown option "order".'],
]);

test('a posts source reads the posts index, filtered to its types', function () {
    $source = SuggestDefinition::fromArray('site', ['sources' => ['s' => ['post_types' => ['post', 'page']]]])->sources['s'];

    expect($source->indexBase())->toBe('posts')
        ->and($source->titleField())->toBe('post_title')
        ->and($source->filter())->toBe('post_type IN ["post", "page"]')
        ->and($source->isIndex())->toBeFalse();
});

test('a terms source filters on its taxonomies, quoting them', function () {
    $source = new SuggestSource('t', SuggestSource::TERMS, ['category', 'a"b'], 3, '');

    expect($source->indexBase())->toBe('taxonomies')
        ->and($source->titleField())->toBe('name')
        ->and($source->filter())->toBe('taxonomy IN ["category", "a\"b"]')
        ->and($source->isPosts())->toBeFalse();
});

test('an index source reads another plugin\'s index, with the filter it declares', function (?IndexSource $index, string $title, string $filter) {
    $source = new SuggestSource('i', SuggestSource::INDEX, ['places'], 5, '', index: $index);

    expect($source->indexBase())->toBe('places')
        ->and($source->titleField())->toBe($title)
        ->and($source->filter())->toBe($filter);
})->with([
    'with a filter' => [new IndexSource('id', 'name', null, 'public = true'), 'name', 'public = true'],
    'without' => [new IndexSource('id', 'name'), 'name', ''],
    'without an index' => [null, '', ''],
]);

test('the registry validates once and forgets on demand', function () {
    SuggestRegistry::declare('a', ['sources' => ['p' => ['post_types' => ['post']]]]);
    $first = SuggestRegistry::get('a');

    expect(SuggestRegistry::get('a'))->toBe($first)
        ->and(SuggestRegistry::has('a'))->toBeTrue();

    SuggestRegistry::declare('a', ['sources' => ['p' => ['post_types' => ['page']]]]);

    expect(SuggestRegistry::get('a')->postTypes())->toBe(['page']);

    SuggestRegistry::declare('broken', []);

    expect(SuggestRegistry::errors())->toBe(['a' => [], 'broken' => ['sources is required: at least one group of suggestions.']])
        ->and(fn () => SuggestRegistry::get('broken'))->toThrow(InvalidSuggest::class);

    SuggestRegistry::remove('a');

    expect(SuggestRegistry::has('a'))->toBeFalse()
        ->and(SuggestRegistry::ids())->toBe(['broken'])
        ->and(fn () => SuggestRegistry::get('a'))->toThrow(\OutOfBoundsException::class);
});
