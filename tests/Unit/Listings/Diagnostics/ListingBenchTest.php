<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Diagnostics;

use Pollora\MeiliScout\Listings\Diagnostics\ListingBench;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\listingEngine;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\term;

require_once dirname(__DIR__).'/Seo/support.php';
require_once __DIR__.'/listingEngine.php';

const BENCHED = [
    'category' => ['source' => 'taxonomy:category'],
    'price' => ['source' => 'meta:price', 'type' => 'range'],
    'color' => ['source' => 'meta:color'],
    'featured' => ['source' => 'meta:featured'],
];

/**
 * A web server on this machine: it logs each request, waits what delays.json
 * says for the nth request of /projects/, and answers 600 bytes.
 *
 * @return array{url: string, requests: \Closure(): list<array<string, string>>, stop: \Closure(): void}
 */
function webServer(array $delays = []): array
{
    $dir = sys_get_temp_dir().'/meiliscout-bench-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents($dir.'/delays.json', json_encode($delays));
    file_put_contents($dir.'/router.php', <<<'PHP'
<?php
$log = __DIR__.'/requests.log';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$nth = count(array_filter(is_file($log) ? file($log) : [], fn ($line) => json_decode($line, true)['uri'] === $path));
file_put_contents($log, json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'uri' => $_SERVER['REQUEST_URI'], 'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'body' => file_get_contents('php://input')])."\n", FILE_APPEND);
$delays = json_decode(file_get_contents(__DIR__.'/delays.json'), true);
if ($path === '/projects/' && isset($delays[$nth])) {
    usleep($delays[$nth] * 1000);
}
http_response_code($path === '/multi-search' ? 201 : 200);
echo str_repeat('meili ', 100);
PHP);

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-S', $address, $dir.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    // Refused connections warn until the server listens
    set_error_handler(fn (): bool => true);

    try {
        for ($i = 0; $i < 200 && ! ($up = stream_socket_client('tcp://'.$address, $code, $message, 0.1)); $i++) {
            usleep(20000);
        }
    } finally {
        restore_error_handler();
    }

    expect($up)->not->toBeFalse();
    fclose($up);

    return [
        'url' => 'http://'.$address,
        'requests' => fn (): array => array_map(fn (string $line): array => json_decode($line, true), is_file($dir.'/requests.log') ? file($dir.'/requests.log') : []),
        'stop' => function () use ($process, $dir): void {
            proc_terminate($process);
            proc_close($process);
            array_map(unlink(...), glob($dir.'/*'));
            rmdir($dir);
        },
    ];
}

/**
 * The listing's addresses and Meilisearch's public one on that server.
 */
function siteAt(string $url): void
{
    wpStub('get_permalink', $url.'/projects/');
    wpStub('rest_url', fn (string $path): string => $url.'/wp-json/'.$path);
    wpStub('add_query_arg', fn (array $args, string $base): string => $base.'?'.implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($args), $args)));
    $GLOBALS['wp_options']['meiliscout/listings_public_host'] = $url;
    $GLOBALS['wp_options']['meiliscout/listings_key'] = ['uid' => '3f1c2a9e-8b7d-4c6a-9e1f-2a3b4c5d6e7f', 'key' => str_repeat('k', 40), 'index' => 'example_test_posts'];
}

beforeEach(function () {
    isolate();
    $GLOBALS['terms'] = [3 => term(3, 'news', 'News'), 4 => term(4, 'press', 'Press')];
    $this->server = null;
});
afterEach(function () {
    $this->server && ($this->server['stop'])();
    restore();
});

it('benches the first page, page 3, a value and two facets that have results', function () {
    listingEngine(['taxonomies.category.tree' => ['3' => 0, '4' => 2], 'metas.color' => ['red' => 1], 'metas.featured' => ['1' => 9]], 40);
    $states = ListingBench::states(listing('projects', ['transport' => 'client', 'per_page' => 12, 'facets' => BENCHED]));

    expect(array_keys($states))->toBe(['first page', 'page 3', 'category=press', 'category=press, color=red'])
        ->and($states['page 3']->page)->toBe(3)
        ->and($states['category=press']->values)->toBe(['category' => ['press']])
        // The first two list facets only, the range aside
        ->and($states['category=press, color=red']->values)->toBe(['category' => ['press'], 'color' => ['red']]);
});

it('benches the first page alone for a short listing without values', function () {
    listingEngine([], 24);

    expect(array_keys(ListingBench::states(listing('projects', ['transport' => 'client', 'per_page' => 12, 'facets' => BENCHED]))))->toBe(['first page']);
});

it('benches nothing without a route or a first page', function () {
    wpStub('get_permalink', '');

    expect(ListingBench::run(listing('loose')))->toBe([])
        ->and(ListingBench::run(listing('projects', ['route' => ['page' => 5]])))->toBe([]);
});

it('measures the page, the fragment and the counts of each state, three requests to warm up', function (string $transport, string $target, int $queries) {
    $this->server = webServer();
    siteAt($this->server['url']);
    listingEngine([], 5);

    $rows = ListingBench::run(listing('projects', ['transport' => $transport, 'route' => ['page' => 5], 'facets' => BENCHED]), runs: 2);
    $requests = ($this->server['requests'])();
    $sent = json_decode($requests[10]['body'], true)['queries'];

    expect(array_column($rows, 'target'))->toBe(['page', 'fragment', $target])
        ->and(array_column($rows, 'status'))->toBe([200, 200, 201])
        ->and($rows[0])->toMatchArray(['state' => 'first page', 'url' => $this->server['url'].'/projects/', 'bytes' => 600, 'gzip' => strlen((string) gzencode(str_repeat('meili ', 100), 6))])
        ->and($rows[1]['url'])->toBe($this->server['url'].'/wp-json/meiliscout/v1/listings/projects/fragment?url=%2Fprojects%2F')
        ->and($requests)->toHaveCount(15)
        ->and($requests[10]['method'])->toBe('POST')
        ->and($requests[10]['authorization'])->toStartWith('Bearer eyJ')
        ->and($sent)->toHaveCount($queries)
        // The token adds the base filter: the browser sends none
        ->and($sent[0])->not->toHaveKey('filter');
})->with([
    'the fragment transport' => ['fragment', 'counts', 1],
    'the client transport, its cards too' => ['client', 'counts + cards', 2],
]);

it('measures no counts without a key to sign a token', function () {
    $this->server = webServer();
    siteAt($this->server['url']);
    listingEngine([]);
    unset($GLOBALS['wp_options']['meiliscout/listings_key']);
    $GLOBALS['transients']['meiliscout_listings_key_failed'] = 1;

    $rows = ListingBench::run(listing('projects', ['route' => ['page' => 5]]), runs: 1);

    expect(array_column($rows, 'target'))->toBe(['page', 'fragment']);
});

it('takes the median of the runs, without the warm up', function (int $runs, array $delays) {
    $this->server = webServer($delays);
    siteAt($this->server['url']);
    listingEngine([]);

    $page = ListingBench::run(listing('projects', ['route' => ['page' => 5]]), runs: $runs)[0];

    expect($page['ms'])->toBeGreaterThanOrEqual(110.0)->toBeLessThan(290.0);
})->with([
    // Warm up 400 ms; then 0, 120 and 400: the middle one
    'an odd number of runs' => [3, [400, 400, 400, 400, 120, 0]],
    // Then 0 and 240: halfway
    'an even number' => [2, [400, 400, 400, 240, 0]],
]);
