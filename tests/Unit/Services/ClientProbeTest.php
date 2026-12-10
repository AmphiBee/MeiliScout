<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Nyholm\Psr7\Factory\Psr17Factory;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexSettings;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once __DIR__.'/indexingDoubles.php';

/** Meilisearch answering every request with this, the requests kept. */
function meiliAnswering(string $body, int $status = 200, ?array &$requests = null): void
{
    $requests = [];
    $http = new MockHttpClient(function (string $method, string $url) use ($body, $status, &$requests): MockResponse {
        $requests[] = "{$method} {$url}";

        return new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    });
    $factory = new Psr17Factory;
    (new \ReflectionProperty(ClientFactory::class, 'httpClient'))->setValue(null, new Psr18Client($http, $factory, $factory));
}

function configuredHost(): string
{
    update_option('meiliscout/meili_host', 'https://meili.example.test');
    update_option('meiliscout/meili_key', 'admin-key');

    return 'meiliscout_probe_'.md5('https://meili.example.test|admin-key');
}

beforeEach(function () {
    freshIndexingState();
    $this->httpClient = (new \ReflectionProperty(ClientFactory::class, 'httpClient'))->getValue();
});

afterEach(function () {
    (new \ReflectionProperty(ClientFactory::class, 'httpClient'))->setValue(null, $this->httpClient);
    restoreIndexingState();
});

it('probes the health of a host once and trusts a good answer for five minutes', function () {
    $transient = configuredHost();
    meiliAnswering('{"status":"available"}', requests: $requests);

    expect(ClientFactory::getClient())->toBeInstanceOf(Client::class);
    ClientFactory::reset();
    expect(ClientFactory::getClient())->toBeInstanceOf(Client::class)
        ->and($requests)->toBe(['GET https://meili.example.test/health'])
        ->and(wpCalls('set_transient'))->toBe([[$transient, 'available', 300]]);
});

it('gives no client for a host that is not available, and asks again after thirty seconds', function (string $body, int $status) {
    $transient = configuredHost();
    meiliAnswering($body, $status);

    expect(ClientFactory::getClient())->toBeNull()
        ->and(wpCalls('set_transient'))->toBe([[$transient, 'unavailable', 30]]);
})->with([
    'another status' => ['{"status":"starting"}', 200],
    'an error' => ['{"message":"down","code":"internal"}', 500],
]);

it('gives no client when the HTTP client cannot be built', function () {
    configuredHost();
    (new \ReflectionProperty(ClientFactory::class, 'httpClient'))->setValue(null, null);
    $GLOBALS['filters']['meiliscout/http_client_options'] = ['not_an_option' => true];

    expect(ClientFactory::getClient())->toBeNull()
        ->and(wpCalls('set_transient'))->toBe([]);
});

it('builds a client to test settings, without contacting the host', function () {
    meiliAnswering('{}', requests: $requests);

    expect(ClientFactory::build('http://localhost:7700', 'key'))->toBeInstanceOf(Client::class)
        ->and($requests)->toBe([]);
});

it('refuses to build a client for what is not a URL', function () {
    expect(fn () => ClientFactory::build('localhost', 'key'))->toThrow(\InvalidArgumentException::class, 'localhost');
});

it('waits for Meilisearch as long as the admin said', function (mixed $setting, int $seconds) {
    update_option('meiliscout/http_timeout', $setting);

    expect(ClientFactory::timeout())->toBe($seconds);
})->with([
    'set' => ['3', 3],
    'zero' => [0, 10],
    'negative' => [-1, 10],
]);

it('applies a new maximum number of results to the index searches read', function () {
    update_option('meiliscout/max_total_hits', 200);
    (new \ReflectionProperty(ClientFactory::class, 'instance'))->setValue(null, $client = $this->createMock(Client::class));
    $index = $this->createMock(Indexes::class);
    $client->expects($this->once())->method('index')->with('example_test_posts')->willReturn($index);
    $index->expects($this->once())->method('updatePagination')->with(['maxTotalHits' => 200]);

    IndexSettings::pushMaxTotalHits();
});

it('leaves the maximum number of results to the next indexation when Meilisearch refuses it', function () {
    (new \ReflectionProperty(ClientFactory::class, 'instance'))->setValue(null, $client = $this->createMock(Client::class));
    $client->expects($this->once())->method('index')->willThrowException(new \RuntimeException('down'));

    expect(fn () => IndexSettings::pushMaxTotalHits())->not->toThrow(\Throwable::class);
});
