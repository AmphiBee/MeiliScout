<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Transport;

use Pollora\MeiliScout\Contracts\Indexable;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Suggest\Transport\RestController;
use Pollora\MeiliScout\Suggest\Transport\SuggestKey;
use Pollora\MeiliScout\Suggest\Transport\SuggestTokens;

use function Pollora\MeiliScout\Tests\Unit\Admin\claims;

use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\keyRoutes;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\logged;

use const Pollora\MeiliScout\Tests\Unit\Admin\NEW_KEY_UID;

use function Pollora\MeiliScout\Tests\Unit\Admin\noMeili;

require_once dirname(__DIR__, 2).'/Listings/wordpress.php';
require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

const SUGGEST_UID = 'bbbbbbbb-1111-4222-8333-444444444444';

const DEFAULT_INDEXES = ['example_test_posts', 'example_test_taxonomies'];

function otherIndexable(string $base): Indexable
{
    return new class($base) implements Indexable
    {
        public function __construct(private string $base) {}

        public function getIndexName(): string
        {
            return IndexNames::target($this->base);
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

function savedSuggestKey(array $indexes = DEFAULT_INDEXES): void
{
    $GLOBALS['wp_options']['meiliscout/suggest_key'] = ['uid' => SUGGEST_UID, 'key' => str_repeat('s', 64), 'indexes' => $indexes];
}

function declareField(array $args = []): void
{
    SuggestRegistry::declare('site', $args + [
        'transport' => 'rest',
        'sources' => [
            'pages' => ['type' => 'posts', 'post_types' => ['post'], 'limit' => 4],
            'topics' => ['type' => 'terms', 'taxonomies' => ['category'], 'limit' => 3],
        ],
    ]);
}

/**
 * @return array{0: mixed, 1: int} What the callback returned within one hour, and that hour's start
 */
function inOneHour(callable $callback): array
{
    do {
        $hour = intdiv(time(), 3600) * 3600;
        $result = $callback();
    } while ($hour !== intdiv(time(), 3600) * 3600);

    return [$result, $hour];
}

beforeEach(function () {
    freshSite();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['category'];
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test';
});

afterEach(function () {
    SuggestRegistry::reset();
    forgetClients();
    $GLOBALS['listings_wordpress'] = false;
    leaveSite();
});

it('makes a search-only key for the posts and taxonomies indexes', function () {
    $meili = (new FakeMeili(keyRoutes()))->install();

    expect(SuggestKey::get())->toBe(['uid' => NEW_KEY_UID, 'key' => str_repeat('k', 64)])
        ->and($meili->sent('POST', '/keys')[0]['body'])->toMatchArray(['actions' => ['search'], 'indexes' => DEFAULT_INDEXES, 'expiresAt' => null])
        ->and($GLOBALS['wp_options']['meiliscout/suggest_key'])->toBe(['uid' => NEW_KEY_UID, 'key' => str_repeat('k', 64), 'indexes' => DEFAULT_INDEXES]);
});

it('keeps a key that searches at least what the field reads', function () {
    savedSuggestKey([...DEFAULT_INDEXES, 'example_test_places']);
    $meili = (new FakeMeili)->install();

    expect(SuggestKey::get()['uid'])->toBe(SUGGEST_UID)
        ->and($meili->requests)->toBe([]);
});

it('replaces a key that cannot search an index of the field, keeping those still declared', function () {
    $GLOBALS['filters']['meiliscout/indexables'] = [new PostIndexable, otherIndexable('places'), otherIndexable('shops')];
    savedSuggestKey([...DEFAULT_INDEXES, 'example_test_places', 'example_test_gone']);
    $meili = (new FakeMeili(keyRoutes() + ['DELETE /keys/'.SUGGEST_UID => [204, null]]))->install();

    SuggestKey::get(['shops']);

    expect($meili->sent('POST', '/keys')[0]['body']['indexes'])->toBe([...DEFAULT_INDEXES, 'example_test_shops', 'example_test_places'])
        ->and($meili->sent('DELETE', '/keys/'.SUGGEST_UID))->toHaveCount(1);
});

it('rotates to a new key and deletes the previous one', function () {
    savedSuggestKey();
    $meili = (new FakeMeili(keyRoutes() + ['DELETE /keys/'.SUGGEST_UID => [204, null]]))->install();

    expect(SuggestKey::rotate()['uid'])->toBe(NEW_KEY_UID)
        ->and(wpCalls('delete_transient'))->toBe([['meiliscout_suggest_key_failed']])
        ->and($meili->sent('DELETE', '/keys/'.SUGGEST_UID))->toHaveCount(1);
});

it('keeps the new key when the previous one is already gone', function () {
    savedSuggestKey();
    (new FakeMeili(keyRoutes()))->install();

    expect(SuggestKey::rotate()['uid'])->toBe(NEW_KEY_UID);
});

it('waits five minutes after a refusal', function () {
    $meili = (new FakeMeili(['POST /keys' => [403, ['message' => 'Not allowed.', 'code' => 'invalid_api_key', 'type' => 'auth', 'link' => '']]]))->install();

    $log = logged(fn () => SuggestKey::get());

    expect($log)->toContain('could not create the suggest key: Not allowed.')
        ->and(wpCalls('set_transient'))->toBe([['meiliscout_suggest_key_failed', 1, 300]])
        ->and(SuggestKey::get())->toBeNull()
        ->and($meili->requests)->toHaveCount(1);
});

it('makes no key without a Meilisearch to ask', function () {
    noMeili();
    $GLOBALS['wp_options']['meiliscout/meili_host'] = '';

    expect(SuggestKey::get())->toBeNull()->and(wpCalls('set_transient'))->toBe([]);
});

it('tells which key is saved without its secret, or nothing', function (mixed $saved, ?array $expected) {
    $GLOBALS['wp_options']['meiliscout/suggest_key'] = $saved;

    expect(SuggestKey::saved())->toBe($expected);
})->with([
    'a key' => [['uid' => 'u', 'key' => 'secret', 'indexes' => ['posts']], ['uid' => 'u', 'indexes' => ['posts']]],
    'no indexes' => [['uid' => 'u', 'key' => 'secret'], null],
    'nothing' => [null, null],
]);

it('signs a token restricted to what the field reads, until a day after the hour', function () {
    savedSuggestKey();
    declareField();
    (new FakeMeili)->install();
    $GLOBALS['wp_options']['meiliscout/listings_public_host'] = 'https://search.example.test';

    [$token, $hour] = inOneHour(fn () => SuggestTokens::forDefinition(SuggestRegistry::get('site')));
    $claims = claims($token['value']);

    expect($token['exp'])->toBe($hour + 86400)
        ->and($token['host'])->toBe('https://search.example.test')
        ->and($claims['exp'])->toBe($token['exp'])
        ->and($claims['apiKeyUid'])->toBe(SUGGEST_UID)
        ->and(array_keys($claims['searchRules']))->toBe(DEFAULT_INDEXES)
        ->and($claims['searchRules']['example_test_posts']['filter'])->toContain("post_status = 'publish'")->toContain('has_password')
        ->and($claims['searchRules']['example_test_taxonomies'])->toBe(['filter' => 'taxonomy IN ["category"]']);
});

it('lasts what the filter says, an hour at least', function (int $filtered, int $lifetime) {
    savedSuggestKey();
    declareField();
    (new FakeMeili)->install();
    $GLOBALS['filters']['meiliscout/suggest/token_lifetime'] = $filtered;

    [$token, $hour] = inOneHour(fn () => SuggestTokens::forDefinition(SuggestRegistry::get('site')));

    expect($token['exp'])->toBe($hour + $lifetime);
})->with(['two days' => [172800, 172800], 'too short' => [1, 3600]]);

it('logs why a token could not be signed', function () {
    savedSuggestKey();
    declareField();
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'not a host';

    $token = 'unset';
    $log = logged(function () use (&$token) {
        $token = SuggestTokens::forDefinition(SuggestRegistry::get('site'));
    });

    expect($token)->toBeNull()->and($log)->toContain('could not sign a suggest token');
});

it('serves a fresh token, cacheable five minutes', function () {
    savedSuggestKey();
    declareField();
    (new FakeMeili)->install();

    $response = RestController::token(new \WP_REST_Request(['id' => 'site']));

    expect(claims($response->get_data()['value'])['apiKeyUid'])->toBe(SUGGEST_UID)
        ->and($response->get_headers())->toBe(['Cache-Control' => 'public, max-age=300']);
});

it('answers 503 when no token can be signed', function () {
    declareField();
    $GLOBALS['transients']['meiliscout_suggest_key_failed'] = 1;

    $response = RestController::token(new \WP_REST_Request(['id' => 'site']));

    expect($response->get_error_code())->toBe('meiliscout_no_token')
        ->and($response->get_error_data())->toBe(['status' => 503]);
});

it('answers 404 for a field that is not declared or cannot be served', function (string $id) {
    SuggestRegistry::declare('broken', []);

    foreach ([RestController::token(...), RestController::search(...)] as $endpoint) {
        $response = $endpoint(new \WP_REST_Request(['id' => $id, 'q' => 'bee']));

        expect($response->get_error_code())->toBe('meiliscout_unknown_suggest')
            ->and($response->get_error_data())->toBe(['status' => 404]);
    }
})->with(['unknown', 'broken']);

it('searches for no field whose browser asks Meilisearch itself', function () {
    declareField(['transport' => 'direct']);
    $meili = (new FakeMeili)->install();

    $response = RestController::search(new \WP_REST_Request(['id' => 'site', 'q' => 'bee']));

    expect($response->get_error_code())->toBe('meiliscout_suggest_direct')
        ->and($response->get_error_data())->toBe(['status' => 404])
        ->and($meili->requests)->toBe([]);
});

it('sends one search per source, each inside the filter a token would add', function () {
    declareField();
    $meili = (new FakeMeili(['POST /multi-search' => ['results' => [['hits' => [['ID' => 1]]], ['hits' => []]]]]))->install();

    $response = RestController::search(new \WP_REST_Request(['id' => 'site', 'q' => "  busy \n\t bee  "]));
    $queries = $meili->sent('POST', '/multi-search')[0]['body']['queries'];
    $definition = SuggestRegistry::get('site');

    expect($response->get_data())->toBe(['results' => [['hits' => [['ID' => 1]]], ['hits' => []]]])
        ->and($response->get_headers())->toBe(['Cache-Control' => 'public, max-age=60'])
        ->and(array_column($queries, 'indexUid'))->toBe(DEFAULT_INDEXES)
        ->and(array_column($queries, 'q'))->toBe(['busy bee', 'busy bee'])
        ->and(array_column($queries, 'limit'))->toBe([4, 3])
        ->and($queries[0]['filter'][0])->toStartWith('('.SuggestTokens::postsFilter($definition).') AND (')
        ->and($queries[1]['filter'][0])->toStartWith('(taxonomy IN ["category"]) AND (')
        ->and($queries[0]['highlightPreTag'])->toBe("\u{E000}")
        ->and($queries[0]['highlightPostTag'])->toBe("\u{E001}")
        ->and($queries[0]['attributesToRetrieve'])->not->toBeEmpty()
        ->and($queries[0])->not->toHaveKey('showRankingScore');
});

it('cuts a query at a hundred characters', function () {
    declareField();
    $meili = (new FakeMeili(['POST /multi-search' => ['results' => []]]))->install();

    RestController::search(new \WP_REST_Request(['id' => 'site', 'q' => str_repeat('é', 150)]));

    expect($meili->requests[0]['body']['queries'][0]['q'])->toBe(str_repeat('é', 100));
});

it('ranks each weight apart when the posts are weighed', function () {
    $GLOBALS['wp_options']['meiliscout/search_weights'] = ['post' => ['post_title' => 4, 'content_text' => 1]];
    declareField();
    $meili = (new FakeMeili(['POST /multi-search' => ['results' => []]]))->install();

    RestController::search(new \WP_REST_Request(['id' => 'site', 'q' => 'bee']));
    $queries = $meili->sent('POST', '/multi-search')[0]['body']['queries'];

    expect($queries)->toHaveCount(3)
        ->and($queries[0]['attributesToSearchOn'])->toBe(['post_title'])
        ->and($queries[1]['attributesToSearchOn'])->toBe(['content_text'])
        ->and($queries[0]['showRankingScore'])->toBeTrue()
        ->and($queries[2])->not->toHaveKey('attributesToSearchOn');
});

it('says Meilisearch cannot be reached', function () {
    declareField();
    noMeili();

    $response = RestController::search(new \WP_REST_Request(['id' => 'site', 'q' => 'bee']));

    expect($response->get_error_code())->toBe('meiliscout_no_engine')
        ->and($response->get_error_data())->toBe(['status' => 503]);
});

it('keeps the reason of a failed search in the log, not in the answer', function () {
    declareField();
    (new FakeMeili(['POST /multi-search' => [500, ['message' => 'index internals', 'code' => 'internal', 'type' => 'internal', 'link' => '']]]))->install();

    $response = null;
    $log = logged(function () use (&$response) {
        $response = RestController::search(new \WP_REST_Request(['id' => 'site', 'q' => 'bee']));
    });

    expect($response->get_error_code())->toBe('meiliscout_engine_error')
        ->and($response->get_error_message())->toBe('The search failed.')
        ->and($response->get_error_data())->toBe(['status' => 502])
        ->and($log)->toContain('index internals');
});
