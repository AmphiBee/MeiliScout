<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Transport;

use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Transport\RestController;
use Pollora\MeiliScout\Listings\Transport\TenantTokens;

use function Pollora\MeiliScout\Tests\Unit\Admin\claims;

use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\logged;

require_once dirname(__DIR__).'/wordpress.php';
require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

const KEY_UID = 'aaaaaaaa-1111-4222-8333-444444444444';

beforeEach(function () {
    freshSite();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test/';
    $GLOBALS['wp_options']['meiliscout/listings_key'] = ['uid' => KEY_UID, 'key' => str_repeat('s', 64), 'index' => 'example_test_posts'];
    DefinitionRegistry::declare('news', ['post_types' => ['post']]);
    (new FakeMeili)->install();
});

afterEach(function () {
    DefinitionRegistry::reset();
    forgetClients();
    $GLOBALS['listings_wordpress'] = false;
    leaveSite();
});

/**
 * The token and the top of the hour it was signed in.
 *
 * @return array{0: array{value: string, exp: int}, 1: int}
 */
function listingToken(): array
{
    do {
        $hour = intdiv(time(), 3600) * 3600;
        $token = TenantTokens::forListing(DefinitionRegistry::get('news'));
    } while ($hour !== intdiv(time(), 3600) * 3600);

    return [$token, $hour];
}

it('signs a token that only reads the published posts of the listing, until a day after the hour', function () {
    [$token, $hour] = listingToken();
    $claims = claims($token['value']);

    expect($token['exp'])->toBe($hour + 86400)
        ->and($claims['exp'])->toBe($token['exp'])
        ->and($claims['apiKeyUid'])->toBe(KEY_UID)
        ->and(array_keys($claims['searchRules']))->toBe(['example_test_posts'])
        ->and($claims['searchRules']['example_test_posts']['filter'])->toContain("post_status = 'publish'")
        ->toContain('post_type')
        ->toContain('has_password');
});

it('lasts what the filter says, an hour at least', function (int $filtered, int $lifetime) {
    $GLOBALS['filters']['meiliscout/listings/token_lifetime'] = $filtered;

    [$token, $hour] = listingToken();

    expect($token['exp'])->toBe($hour + $lifetime);
})->with([
    'two days' => [172800, 172800],
    'too short' => [60, 3600],
]);

it('signs nothing without a key', function () {
    unset($GLOBALS['wp_options']['meiliscout/listings_key']);
    $GLOBALS['transients']['meiliscout_listings_key_failed'] = 1;

    expect(TenantTokens::forListing(DefinitionRegistry::get('news')))->toBeNull();
});

it('logs why a token could not be signed', function () {
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'not a host';

    $token = 'unset';
    $log = logged(function () use (&$token) {
        $token = TenantTokens::forListing(DefinitionRegistry::get('news'));
    });

    expect($token)->toBeNull()->and($log)->toContain('could not sign a listing token: Invalid Meilisearch host');
});

it('sends browsers to the public host, else to the one the server uses', function (string $public, string $expected) {
    $GLOBALS['wp_options']['meiliscout/listings_public_host'] = $public;

    expect(TenantTokens::publicHost())->toBe($expected);
})->with([
    'a public host' => ['https://search.example.test/', 'https://search.example.test'],
    'none' => ['', 'http://meili.example.test'],
]);

it('serves a fresh token, cacheable five minutes', function () {
    $response = RestController::token(new \WP_REST_Request(['id' => 'news']));

    expect($response->get_status())->toBe(200)
        ->and(claims($response->get_data()['value'])['apiKeyUid'])->toBe(KEY_UID)
        ->and($response->get_headers())->toBe(['Cache-Control' => 'public, max-age=300']);
});

it('answers 503 when no token can be signed', function () {
    unset($GLOBALS['wp_options']['meiliscout/listings_key']);
    $GLOBALS['transients']['meiliscout_listings_key_failed'] = 1;

    $response = RestController::token(new \WP_REST_Request(['id' => 'news']));

    expect($response->get_error_code())->toBe('meiliscout_no_token')
        ->and($response->get_error_data())->toBe(['status' => 503]);
});
