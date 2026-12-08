<?php

declare(strict_types=1);

use Meilisearch\Client;
use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Exceptions\ApiException;
use Pollora\MeiliScout\Config\Config;
use Pollora\MeiliScout\Contracts\Indexable;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Suggest\Definition\InvalidSuggest;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Suggest\Diagnostics\SuggestChecks;
use Pollora\MeiliScout\Suggest\Render\Plan;
use Pollora\MeiliScout\Suggest\Suggest;
use Pollora\MeiliScout\Suggest\Transport\SuggestKey;
use Pollora\MeiliScout\Suggest\Transport\SuggestTokens;

/*
 * A field suggesting the documents of another plugin's index, on a real
 * Meilisearch: what its token opens, what the REST transport returns, and
 * how the suggest key follows the indexes fields read.
 */

const ITEST_PLACES = 'itest_places';

/**
 * Another plugin's index, as meiliscout/indexables gives it.
 */
function itestPlaces(): Indexable
{
    return new class implements Indexable
    {
        public function getIndexName(): string
        {
            return IndexNames::target(ITEST_PLACES);
        }

        public function getPrimaryKey(): string
        {
            return 'code';
        }

        public function getIndexSettings(): array
        {
            return ['filterableAttributes' => ['open']];
        }

        public function getItems(?int $offset = null, ?int $limit = null): iterable
        {
            return [];
        }

        public function formatForIndexing(mixed $item): array
        {
            return (array) $item;
        }

        public function formatForSearch(array $hit): array
        {
            return $hit;
        }
    };
}

function itestDeclarePlaces(): void
{
    add_filter('meiliscout/indexables', 'itestAddPlaces');
}

function itestForgetPlaces(): void
{
    remove_filter('meiliscout/indexables', 'itestAddPlaces');
}

/**
 * @param  list<Indexable>  $indexables
 * @return list<Indexable>
 */
function itestAddPlaces(array $indexables): array
{
    return [...$indexables, itestPlaces()];
}

function itestWaitForTasks(): void
{
    $admin = ClientFactory::getClient();
    for ($i = 0; $i < 40 && $admin->getTasks((new TasksQuery)->setStatuses(['enqueued', 'processing']))->getTotal() > 0; $i++) {
        usleep(250_000);
    }
}

/**
 * A client holding a field's token, as a browser does.
 */
function itestBrowser(string $field): Client
{
    $token = SuggestTokens::forDefinition(SuggestRegistry::get($field));
    expect($token)->not->toBeNull();

    return ClientFactory::build((string) Config::get('meili_host'), $token['value']);
}

beforeAll(function () {
    $admin = ClientFactory::getClient();
    $index = $admin->index(IndexNames::active(ITEST_PLACES));
    $admin->createIndex(IndexNames::active(ITEST_PLACES), ['primaryKey' => 'code']);
    $index->updateFilterableAttributes(['open']);
    $index->addDocuments([
        ['code' => '13400-aubagne', 'label' => '13400 Aubagne', 'open' => true, 'agency_id' => 7, 'secret' => 'hidden'],
        ['code' => '69003-lyon', 'label' => '69003 Lyon 3', 'open' => false, 'agency_id' => 9, 'secret' => 'hidden'],
        ['code' => '33000-bordeaux', 'label' => '33000 Bordeaux', 'open' => true, 'agency_id' => 4, 'secret' => 'hidden'],
    ]);
    itestWaitForTasks();
});

afterAll(function () {
    ClientFactory::getClient()->deleteIndex(IndexNames::active(ITEST_PLACES));
    // The other tests' key searches the posts and taxonomies indexes only
    SuggestKey::rotate();
});

beforeEach(function () {
    itestDeclarePlaces();
    SuggestRegistry::declare('places-open', [
        'sources' => ['places' => ['type' => 'index', 'index' => ITEST_PLACES, 'title' => 'label', 'filter' => 'open = true', 'fields' => ['agency_id']]],
        'search_param' => '_place',
    ]);
    SuggestRegistry::declare('places-all', [
        'sources' => ['places' => ['type' => 'index', 'index' => ITEST_PLACES, 'title' => 'label']],
    ]);
    SuggestRegistry::declare('places-rest', [
        'transport' => 'rest',
        'sources' => ['places' => ['type' => 'index', 'index' => ITEST_PLACES, 'title' => 'label', 'filter' => 'open = true', 'fields' => ['agency_id']]],
    ]);
    SuggestRegistry::declare('posts-only', ['sources' => ['posts' => ['post_types' => ['post']]]]);
});

afterEach(function () {
    foreach (['places-open', 'places-all', 'places-rest', 'posts-only'] as $id) {
        SuggestRegistry::remove($id);
    }
    itestForgetPlaces();
});

test('declaring another plugin\'s index does not replace the key of fields that do not read it', function () {
    itestForgetPlaces();
    SuggestKey::rotate();
    $before = SuggestKey::saved();
    itestDeclarePlaces();

    expect(SuggestTokens::forDefinition(SuggestRegistry::get('posts-only')))->not->toBeNull()
        ->and(SuggestKey::saved())->toBe($before)
        ->and($before['indexes'])->toBe([IndexNames::active('posts'), IndexNames::active('taxonomies')]);
});

test('a field reading the index adds it to the key, and the other fields keep that key', function () {
    itestBrowser('places-open');
    $after = SuggestKey::saved();

    expect($after['indexes'])->toBe([IndexNames::active('posts'), IndexNames::active('taxonomies'), IndexNames::active(ITEST_PLACES)])
        ->and(ClientFactory::getClient()->getKey($after['uid'])->getIndexes())->toBe($after['indexes']);

    itestBrowser('posts-only');
    expect(SuggestKey::saved())->toBe($after);
});

test('rotating keeps the index while a plugin declares it, and drops it once none does', function () {
    itestBrowser('places-open');
    SuggestKey::rotate();
    expect(SuggestKey::saved()['indexes'])->toContain(IndexNames::active(ITEST_PLACES));

    itestForgetPlaces();
    SuggestKey::rotate();
    expect(SuggestKey::saved()['indexes'])->toBe([IndexNames::active('posts'), IndexNames::active('taxonomies')]);
});

test('the token reads the documents the source\'s filter lets through, and a browser cannot widen it', function () {
    $index = itestBrowser('places-open')->index(IndexNames::active(ITEST_PLACES));
    $hits = $index->search('', ['limit' => 10])->getHits();
    $widened = $index->search('', ['filter' => 'open = false OR open = true', 'limit' => 10])->getHits();

    expect(array_column($hits, 'code'))->toEqualCanonicalizing(['13400-aubagne', '33000-bordeaux'])
        ->and(array_column($widened, 'code'))->toEqualCanonicalizing(['13400-aubagne', '33000-bordeaux']);
});

test('a source without a filter reads the whole index', function () {
    $hits = itestBrowser('places-all')->index(IndexNames::active(ITEST_PLACES))->search('', ['limit' => 10])->getHits();

    expect($hits)->toHaveCount(3);
});

test('a token opens only the indexes its field reads', function (string $field, string $base) {
    expect(fn () => itestBrowser($field)->index(IndexNames::active($base))->search('', ['limit' => 1]))
        ->toThrow(ApiException::class);
})->with([
    'the posts of a field reading another index' => ['places-open', 'posts'],
    'another index from a posts field' => ['posts-only', ITEST_PLACES],
]);

test('the plan tells the client which fields hold the id, the title and the address', function () {
    $source = Plan::forDefinition(SuggestRegistry::get('places-open'))['sources'][0];

    expect($source['type'])->toBe('index')
        ->and($source['fields'])->toBe(['id' => 'code', 'title' => 'label', 'url' => null])
        ->and($source['search']['filter'])->toBe('open = true')
        ->and($source['search']['indexUid'])->toBe(IndexNames::active(ITEST_PLACES))
        ->and($source['search']['attributesToHighlight'])->toBe(['label']);
});

test('the REST transport applies the source\'s filter and returns only the fields the field reads', function () {
    $request = new WP_REST_Request('GET', '/meiliscout/v1/suggest/places-rest/search');
    $request->set_param('q', '');
    $response = rest_do_request($request);
    $hits = $response->get_data()['results'][0]['hits'];

    expect($response->get_status())->toBe(200)
        ->and(array_column($hits, 'code'))->toEqualCanonicalizing(['13400-aubagne', '33000-bordeaux']);

    foreach ($hits as $hit) {
        expect($hit)->toHaveKeys(['code', 'label', 'agency_id'])->not->toHaveKey('secret');
    }
});

test('the checks count the documents the source\'s filter lets through and say browsers read them whole', function () {
    $report = SuggestChecks::report('places-open');

    expect($report['valid'])->toBeTrue()
        ->and($report['sources'][0])->toMatchArray(['key' => 'places', 'type' => 'index', 'documents' => 2])
        ->and(array_column($report['checks'], 'code'))->toContain('index_fields')->not->toContain('empty_source')->not->toContain('token_refused');
});

test('without a filter, the checks count the whole index', function () {
    expect(SuggestChecks::report('places-all')['sources'][0]['documents'])->toBe(3);
});

test('a filter no document passes is said to be the reason the source is empty', function () {
    SuggestRegistry::remove('places-open');
    SuggestRegistry::declare('places-open', [
        'sources' => ['places' => ['type' => 'index', 'index' => ITEST_PLACES, 'title' => 'label', 'filter' => 'open = true AND open = false']],
    ]);

    $report = SuggestChecks::report('places-open');
    $warnings = array_column($report['checks'], 'message', 'code');

    expect($report['sources'][0]['documents'])->toBe(0)
        ->and($warnings['empty_source'] ?? '')->toMatch('/filt(er|re)/');
});

test('without the plugin that declares it, the field is refused with its reason', function () {
    itestForgetPlaces();
    SuggestRegistry::remove('places-open');
    SuggestRegistry::declare('places-open', [
        'sources' => ['places' => ['type' => 'index', 'index' => ITEST_PLACES, 'title' => 'label']],
    ]);

    expect(fn () => SuggestRegistry::get('places-open'))
        ->toThrow(InvalidSuggest::class, 'no plugin declares the index "itest_places"');
});

test('the field shows the value of its own parameter, else WordPress\'s search, and the value it is given first', function () {
    $previous = $_GET;
    set_query_var('s', 'web');

    try {
        $_GET = ['_place' => '13400 Aubagne'];
        $own = Suggest::render('places-open');
        $_GET = [];
        $fallback = Suggest::render('places-open');
        $_GET = ['_place' => '13400 Aubagne'];
        $given = Suggest::render('places-open', ['value' => 'Given']);
    } finally {
        $_GET = $previous;
        set_query_var('s', '');
    }

    expect($own)->toContain('value="13400 Aubagne"')
        ->and($fallback)->toContain('value="web"')
        ->and($given)->toContain('value="Given"');
});

test('two sources of one index each find their own documents', function () {
    $source = fn (string $filter) => ['type' => 'index', 'index' => ITEST_PLACES, 'title' => 'label', 'filter' => $filter];
    SuggestRegistry::remove('places-rest');
    SuggestRegistry::declare('places-rest', [
        'transport' => 'rest',
        'sources' => ['open' => $source('open = true'), 'closed' => $source('open = false')],
    ]);

    $request = new WP_REST_Request('GET', '/meiliscout/v1/suggest/places-rest/search');
    $request->set_param('q', '');
    $results = rest_do_request($request)->get_data()['results'];

    expect(array_column($results[0]['hits'], 'code'))->toEqualCanonicalizing(['13400-aubagne', '33000-bordeaux'])
        ->and(array_column($results[1]['hits'], 'code'))->toBe(['69003-lyon']);
});
