<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest;

use Pollora\MeiliScout\Contracts\Indexable;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Suggest\Definition\InvalidSuggest;
use Pollora\MeiliScout\Suggest\Definition\SuggestDefinition;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Suggest\Render\Plan;
use Pollora\MeiliScout\Suggest\Transport\SuggestTokens;

require_once dirname(__DIR__).'/Listings/wordpress.php';

/**
 * Another plugin's index, as meiliscout/indexables gives it.
 */
function placesIndexable(): Indexable
{
    return new class implements Indexable
    {
        public function getIndexName(): string
        {
            return IndexNames::target('places');
        }

        public function getPrimaryKey(): string
        {
            return 'id';
        }

        public function getIndexSettings(): array
        {
            return [];
        }

        public function getItems(?int $offset = null, ?int $limit = null): iterable
        {
            return [];
        }

        public function formatForIndexing(mixed $item): array
        {
            return [];
        }

        public function formatForSearch(array $hit): array
        {
            return $hit;
        }
    };
}

/**
 * @return list<string>
 */
function indexSourceErrors(array $source): array
{
    try {
        SuggestDefinition::fromArray('places', ['sources' => ['places' => $source]]);
    } catch (InvalidSuggest $e) {
        return $e->errors;
    }

    return [];
}

beforeEach(function () {
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_options'] = ['meiliscout/indexed_post_types' => ['post']];
    $GLOBALS['filters']['meiliscout/indexables'] = [new PostIndexable, placesIndexable()];
    SuggestRegistry::reset();
});

afterEach(function () {
    $GLOBALS['listings_wordpress'] = false;
    SuggestRegistry::reset();
});

test('a source reads another plugin\'s index, by its base name', function () {
    $definition = SuggestDefinition::fromArray('places', ['sources' => [
        'places' => ['type' => 'index', 'index' => 'places', 'title' => 'label', 'url' => 'link', 'filter' => 'open = true', 'fields' => ['city']],
    ]]);
    $source = $definition->sources['places'];

    expect($source->isIndex())->toBeTrue()
        ->and($source->indexBase())->toBe('places')
        ->and($source->titleField())->toBe('label')
        ->and($source->limit)->toBe(5)
        ->and($source->filter())->toBe('open = true')
        ->and($source->fields)->toBe(['city'])
        ->and($source->index?->primaryKey)->toBe('id')
        ->and($source->index?->url)->toBe('link')
        ->and($source->index?->filter)->toBe('open = true')
        ->and($definition->indexes())->toBe(['places'])
        ->and($definition->postTypes())->toBe([]);
});

test('an index source names a declared index and the fields it reads', function () {
    expect(indexSourceErrors(['type' => 'index']))->toBe([
        'The source "places": index is required, the base name of an index declared through meiliscout/indexables.',
        'The source "places": title must be the name of a document field.',
    ])
        ->and(indexSourceErrors(['type' => 'index', 'index' => 'nowhere', 'title' => 'label']))
        ->toBe(['The source "places": no plugin declares the index "nowhere" through meiliscout/indexables (posts and terms are the posts and terms types).'])
        ->and(indexSourceErrors(['type' => 'index', 'index' => 'posts', 'title' => 'post_title']))
        ->toBe(['The source "places": no plugin declares the index "posts" through meiliscout/indexables (posts and terms are the posts and terms types).'])
        ->and(indexSourceErrors(['type' => 'index', 'index' => 'places', 'title' => 'label', 'url' => 'a.b', 'filter' => ' ', 'fields' => ['ok', 'not ok'], 'post_types' => ['post']]))
        ->toBe([
            'The source "places": url must be the name of a document field.',
            'The source "places": filter must be a Meilisearch filter.',
            'The source "places": "not ok" in fields is not a document field name.',
            'The source "places": unknown option "post_types".',
        ]);
});

test('a token opens another plugin\'s index with its sources\' filters, or whole', function () {
    $filtered = SuggestDefinition::fromArray('places', ['sources' => [
        'open' => ['type' => 'index', 'index' => 'places', 'title' => 'label', 'filter' => 'open = true'],
        'near' => ['type' => 'index', 'index' => 'places', 'title' => 'label', 'filter' => 'zone = 1'],
    ]]);
    $whole = SuggestDefinition::fromArray('places', ['sources' => [
        'open' => ['type' => 'index', 'index' => 'places', 'title' => 'label', 'filter' => 'open = true'],
        'all' => ['type' => 'index', 'index' => 'places', 'title' => 'label'],
    ]]);
    $index = IndexNames::active('places');

    expect(SuggestTokens::rules($filtered))->toBe([$index => ['filter' => '(open = true) OR (zone = 1)']])
        ->and(SuggestTokens::rules($whole))->toBe([$index => null]);
});

test('a document field name followed by a line break is not a field name', function () {
    expect(indexSourceErrors(['type' => 'index', 'index' => 'places', 'title' => "label\n"]))
        ->toBe(['The source "places": title must be the name of a document field.']);
});

it('searches each source of one index within its own filter', function () {
    $source = fn (?string $filter) => array_filter(['type' => 'index', 'index' => 'places', 'title' => 'label', 'filter' => $filter]);
    $definition = SuggestDefinition::fromArray('places', ['sources' => [
        'open' => $source('open = true'),
        'near' => $source('zone = 1'),
        'every' => $source(null),
    ]]);
    $template = ['markup' => '', 'fields' => ['id', 'label'], 'js' => null];

    $searches = array_column(Plan::forDefinition($definition, ['open' => $template, 'near' => $template, 'every' => $template])['sources'], 'search');

    expect($searches[0]['filter'])->toBe('open = true')
        ->and($searches[1]['filter'])->toBe('zone = 1')
        ->and($searches[2])->not->toHaveKey('filter');
});
