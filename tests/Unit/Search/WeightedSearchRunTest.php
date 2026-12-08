<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Search;

use Meilisearch\Client;
use Meilisearch\Contracts\MultiSearchFederation;
use Meilisearch\Contracts\SearchQuery;
use Pollora\MeiliScout\Config\Settings;
use Pollora\MeiliScout\Search\SearchWeights;
use Pollora\MeiliScout\Search\WeightedSearch;
use Pollora\MeiliScout\Services\IndexSettings;

beforeEach(function () {
    $GLOBALS['wp_options'] = [];
    Settings::save('indexed_post_types', ['post']);
    Settings::save(SearchWeights::SETTING, ['post' => ['post_title' => 4, 'content_text' => 1]]);
});

afterEach(fn () => $GLOBALS['wp_options'] = []);

/**
 * A client whose federated search answers the response given, and records what it was sent.
 *
 * @param  array<string, mixed>  $response
 * @param  array{queries: list<array<string, mixed>>, federation: array<string, mixed>}|null  $sent
 */
function federatedClient($test, array $response, ?array &$sent = null): Client
{
    $client = (fn () => $this->createStub(Client::class))->call($test);
    $client->method('multiSearch')->willReturnCallback(function (array $queries, MultiSearchFederation $federation) use ($response, &$sent): array {
        $sent = ['queries' => array_map(fn (SearchQuery $query) => $query->toArray(), $queries), 'federation' => $federation->toArray()];

        return ['processingTimeMs' => 1, 'estimatedTotalHits' => 0, 'limit' => 20, 'offset' => 0, ...$response];
    });

    return $client;
}

it('sends one query per tier, with the options of the search', function () {
    $params = ['q' => 'shoes', 'filter' => 'post_status = "publish"', 'limit' => 10, 'offset' => 5, 'attributesToRetrieve' => ['ID'], 'attributesToHighlight' => ['post_title', ''], 'matchingStrategy' => 'frequency', 'showRankingScore' => 1];

    WeightedSearch::run(federatedClient($this, ['hits' => []], $sent), 'site_posts', $params, ['post']);

    expect($sent['federation'])->toBe(['limit' => 10, 'offset' => 5])
        ->and($sent['queries'])->toHaveCount(2)
        ->and($sent['queries'][0])->toMatchArray([
            'indexUid' => 'site_posts',
            'q' => 'shoes',
            'filter' => ['post_status = "publish"', 'post_type IN ["post"]'],
            'attributesToSearchOn' => ['post_title'],
            'attributesToRetrieve' => ['ID'],
            'attributesToHighlight' => ['post_title'],
            'matchingStrategy' => 'frequency',
            'showRankingScore' => true,
        ])
        ->and((array) $sent['queries'][1]['federationOptions'])->toBe(['weight' => 1.0]);
});

it('turns a page into a limit and an offset', function (array $params, array $federation) {
    WeightedSearch::run(federatedClient($this, ['hits' => []], $sent), '', ['q' => 'x', ...$params], ['post']);

    expect($sent['federation'])->toBe($federation);
})->with([
    'the third page of 10' => [['hitsPerPage' => 10, 'page' => 3], ['limit' => 10, 'offset' => 20]],
    'no page given' => [['hitsPerPage' => 10], ['limit' => 10, 'offset' => 0]],
    'neither' => [[], ['limit' => 20, 'offset' => 0]],
]);

it('answers a paged search as an ordinary one, without what federation adds', function () {
    $response = ['hits' => [['ID' => 3, '_federation' => ['queriesPosition' => 0]]], 'estimatedTotalHits' => 21, 'limit' => 10, 'offset' => 10, 'processingTimeMs' => 2];

    $result = WeightedSearch::run(federatedClient($this, $response), '', ['q' => 'shoes', 'hitsPerPage' => 10, 'page' => 2], ['post']);

    expect($result->getHits())->toBe([['ID' => 3]])
        ->and($result->getTotalHits())->toBe(21)
        ->and($result->getTotalPages())->toBe(3)
        ->and($result->getPage())->toBe(2)
        ->and($result->getHitsPerPage())->toBe(10)
        ->and($result->getQuery())->toBe('shoes')
        ->and($result->getFacetDistribution())->toBe([])
        ->and($result->getRaw())->not->toHaveKeys(['estimatedTotalHits', 'offset', 'limit']);
});

it('keeps the estimate of a search that is not paged', function () {
    $response = ['hits' => [], 'estimatedTotalHits' => 7, 'limit' => 10, 'offset' => 0, 'processingTimeMs' => 1];

    expect(WeightedSearch::run(federatedClient($this, $response), '', ['q' => 'x', 'limit' => 10], ['post'])->getEstimatedTotalHits())->toBe(7);
});

it('explains where each post of a preview ranks', function () {
    $response = ['hits' => [
        ['ID' => '8', 'post_title' => '<b>Bees &amp; honey</b>', 'url' => 'https://example.test/bees', '_federation' => ['queriesPosition' => 1, 'weightedRankingScore' => 0.98765]],
        ['ID' => 9, '_rankingScore' => 0.5],
    ]];

    $hits = WeightedSearch::preview(federatedClient($this, $response, $sent), 'site_posts', 'post', 'bees', ['post_title' => 6, 'content_text' => 2], 3);

    expect($hits)->toBe([
        ['id' => 8, 'title' => 'Bees & honey', 'url' => 'https://example.test/bees', 'score' => 0.988, 'weight' => 2.0, 'fields' => ['content_text']],
        ['id' => 9, 'title' => '', 'url' => '', 'score' => 0.5, 'weight' => 6.0, 'fields' => ['post_title']],
    ])
        ->and($sent['federation'])->toBe(['limit' => 3])
        ->and($sent['queries'][0])->toMatchArray(['filter' => ['post_status = "publish"', 'post_type IN ["post"]'], 'showRankingScore' => true, 'attributesToRetrieve' => ['ID', 'post_title', 'url']]);
});

it('previews nothing without words or weights', function (string $q, array $weights) {
    $client = $this->createMock(Client::class);
    $client->expects($this->never())->method('multiSearch');

    expect(WeightedSearch::preview($client, '', 'post', $q, $weights))->toBe([]);
})->with([
    'no words' => ['', ['post_title' => 1]],
    'every weight at 0' => ['bees', ['post_title' => 0]],
]);

it('searches only the fields the index was given', function () {
    $prefix = (new \ReflectionClassConstant(IndexSettings::class, 'ATTRIBUTES_OPTION_PREFIX'))->getValue();
    $GLOBALS['wp_options'][$prefix.'site_posts'] = ['searchableAttributes' => ['post_title']];

    expect(array_column(WeightedSearch::tiers(['post'], 'site_posts'), 'fields'))->toBe([['post_title']])
        ->and(array_column(WeightedSearch::tiers(['post'], 'other'), 'fields'))->toBe([['post_title'], ['content_text']]);
});
