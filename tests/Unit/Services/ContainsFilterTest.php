<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Pollora\MeiliScout\Services\ContainsFilter;

require_once __DIR__.'/indexingDoubles.php';

function featuresResponse(array|string $body, int $code = 200): array
{
    return ['body' => is_string($body) ? $body : json_encode($body), 'response' => ['code' => $code]];
}

beforeEach(function () {
    freshIndexingState();
    update_option('meiliscout/meili_host', 'https://meili.example.test/');
    update_option('meiliscout/meili_key', 'admin-key');
});

afterEach(fn () => restoreIndexingState());

it('is off until the admin turned it on', function () {
    expect(ContainsFilter::enabled())->toBeFalse();

    update_option('meiliscout/contains_filter', true);

    expect(ContainsFilter::enabled())->toBeTrue();
});

it('asks the instance for its experimental features with the admin key', function () {
    update_option('meiliscout/http_timeout', 4);
    wpStub('wp_remote_request', featuresResponse(['containsFilter' => false]));

    expect(ContainsFilter::state())->toBe(['available' => true, 'enabled' => false, 'error' => null]);

    expect(wpCalls('wp_remote_request'))->toBe([[
        'https://meili.example.test/experimental-features',
        ['method' => 'GET', 'timeout' => 4, 'headers' => ['Authorization' => 'Bearer admin-key', 'Content-Type' => 'application/json']],
    ]]);
});

it('follows a feature turned on or off outside the plugin', function (bool $stored, bool $instance) {
    update_option('meiliscout/contains_filter', $stored);
    wpStub('wp_remote_request', featuresResponse(['containsFilter' => $instance]));

    ContainsFilter::state();

    expect(ContainsFilter::enabled())->toBe($instance);
})->with([
    'turned on' => [false, true],
    'turned off' => [true, false],
]);

it('says an instance without the feature does not have it', function () {
    wpStub('wp_remote_request', featuresResponse(['vectorStore' => true]));

    expect(ContainsFilter::state())->toBe(['available' => false, 'enabled' => false, 'error' => null]);
});

it('reports why the instance did not answer, without changing the setting', function (mixed $response, ?string $error) {
    update_option('meiliscout/contains_filter', true);
    wpStub('wp_remote_request', $response);

    expect(ContainsFilter::state())->toBe(['available' => false, 'enabled' => false, 'error' => $error])
        ->and(ContainsFilter::enabled())->toBeTrue();
})->with([
    'a network error' => [new \WP_Error('http', 'Could not resolve host'), 'Could not resolve host'],
    'a refusal with a message' => [featuresResponse(['message' => 'The provided API key is invalid.'], 403), 'The provided API key is invalid.'],
    'a refusal without one' => [featuresResponse(['code' => 'x'], 500), null],
    'a body that is not JSON' => [featuresResponse('<html>', 200), null],
]);

it('asks nothing without a host and a key', function (string $missing) {
    delete_option($missing);

    expect(ContainsFilter::state())->toBe(['available' => false, 'enabled' => false, 'error' => null])
        ->and(wpCalls('wp_remote_request'))->toBe([]);
})->with(['meiliscout/meili_host', 'meiliscout/meili_key']);

it('turns the feature on the instance, then remembers what the instance says', function () {
    wpStub('wp_remote_request', featuresResponse(['containsFilter' => true]));

    $state = ContainsFilter::set(true);

    [$patch, $get] = wpCalls('wp_remote_request');

    expect($patch[1]['method'])->toBe('PATCH')
        ->and($patch[1]['body'])->toBe('{"containsFilter":true}')
        ->and($get[1]['method'])->toBe('GET')
        ->and($get[1])->not->toHaveKey('body')
        ->and($state)->toBe(['available' => true, 'enabled' => true, 'error' => null])
        ->and(ContainsFilter::enabled())->toBeTrue();
});

it('keeps the setting when the instance refuses the change', function () {
    wpStub('wp_remote_request', fn (string $url, array $args) => $args['method'] === 'PATCH'
        ? featuresResponse(['message' => 'Forbidden'], 403)
        : featuresResponse(['containsFilter' => false]));

    expect(ContainsFilter::set(true)['enabled'])->toBeFalse()
        ->and(ContainsFilter::enabled())->toBeFalse();
});
