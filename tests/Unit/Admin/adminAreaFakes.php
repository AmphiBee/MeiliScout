<?php

declare(strict_types=1);

/*
 * What the tests of the admin, transport and command classes share: the
 * constants and WP-CLI helpers nothing else declares, and a Meilisearch that
 * records what it is asked.
 */

namespace WP_CLI\Utils {
    if (! function_exists('WP_CLI\Utils\format_items')) {
        function format_items($format, $items, $fields)
        {
            return \wpAnswer('WP_CLI\Utils\format_items', [$format, $items, $fields]);
        }
    }

    if (! function_exists('WP_CLI\Utils\get_flag_value')) {
        function get_flag_value($assocArgs, $flag, $default = null)
        {
            return $assocArgs[$flag] ?? $default;
        }
    }
}

namespace {
    foreach (['MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'ARRAY_A' => 'ARRAY_A'] as $name => $value) {
        defined($name) || define($name, $value);
    }
}

namespace Pollora\MeiliScout\Tests\Unit\Admin {

    use Meilisearch\Client;
    use Nyholm\Psr7\Factory\Psr17Factory;
    use Pollora\MeiliScout\Services\ClientFactory;
    use Symfony\Component\HttpClient\MockHttpClient;
    use Symfony\Component\HttpClient\Psr18Client;
    use Symfony\Component\HttpClient\Response\MockResponse;

    const MEILI = 'http://meili.example.test';

    const NEW_KEY_UID = 'ffffffff-1111-4222-8333-444444444444';

    /**
     * A Meilisearch answering over a mock transport: the real SDK builds the
     * requests, which are recorded.
     */
    final class FakeMeili
    {
        /** @var list<array{method: string, path: string, query: string, body: mixed, key: string}> */
        public array $requests = [];

        private readonly Psr18Client $http;

        /**
         * @param  array<string, mixed>  $routes  "METHOD /path" => body, [status, body], or a closure of the request
         */
        public function __construct(public array $routes = [])
        {
            $psr17 = new Psr17Factory;
            $this->http = new Psr18Client(new MockHttpClient($this->answer(...)), $psr17, $psr17);
        }

        /**
         * The requests of a method and path.
         *
         * @return list<array{method: string, path: string, query: string, body: mixed, key: string}>
         */
        public function sent(string $method, string $path): array
        {
            return array_values(array_filter($this->requests, fn (array $r): bool => $r['method'] === $method && $r['path'] === $path));
        }

        public function client(string $key = 'admin-key'): Client
        {
            return new Client(MEILI, $key, $this->http, $this->http, [], $this->http);
        }

        /**
         * Makes it the Meilisearch of the plugin: the admin client, the search
         * client and every client built afterwards.
         */
        public function install(bool $reachable = true): self
        {
            $http = $this->http;
            $admin = $reachable ? $this->client() : null;
            $search = $reachable ? $this->client('search-key') : null;

            \Closure::bind(function () use ($http, $admin, $search): void {
                self::$httpClient = $http;
                self::$instance = $admin;
                self::$searchInstance = $search;
            }, null, ClientFactory::class)();

            return $this;
        }

        /**
         * @param  array<string, mixed>  $options
         */
        private function answer(string $method, string $url, array $options): MockResponse
        {
            $parts = parse_url($url);
            $path = $parts['path'] ?? '/';
            $body = $options['body'] ?? '';
            $body = is_string($body) ? $body : '';
            $key = '';
            foreach ((array) ($options['normalized_headers']['authorization'] ?? []) as $header) {
                $key = (string) preg_replace('/^authorization: Bearer /i', '', $header);
            }

            $request = ['method' => $method, 'path' => $path, 'query' => $parts['query'] ?? '', 'body' => json_decode($body, true), 'key' => $key];
            $this->requests[] = $request;

            $answer = $this->routes["{$method} {$path}"] ?? [404, ['message' => "No {$method} {$path}.", 'code' => 'not_found', 'type' => 'invalid_request', 'link' => '']];
            $answer = $answer instanceof \Closure ? $answer($request) : $answer;
            [$status, $data] = is_array($answer) && array_is_list($answer) && count($answer) === 2 && is_int($answer[0]) ? $answer : [200, $answer];

            return new MockResponse((string) json_encode($data), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        }
    }

    /**
     * The routes of Meilisearch's keys: one is made with the uid WordPress generates.
     *
     * @return array<string, mixed>
     */
    function keyRoutes(string $uid = NEW_KEY_UID): array
    {
        $key = ['uid' => $uid, 'key' => str_repeat('k', 64), 'name' => null, 'description' => null, 'actions' => ['search'], 'indexes' => ['posts'], 'createdAt' => '2026-01-01T00:00:00Z', 'updatedAt' => '2026-01-01T00:00:00Z', 'expiresAt' => null];
        \wpStub('wp_generate_uuid4', $uid);

        return ['POST /keys' => [201, $key], "GET /keys/{$uid}" => $key];
    }

    /**
     * What a tenant token says, its signature aside.
     *
     * @return array<string, mixed>
     */
    function claims(string $token): array
    {
        return (array) json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    /**
     * What error_log() writes while something runs.
     */
    function logged(callable $callback): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'ms-log');
        $previous = ini_set('error_log', $file);

        try {
            $callback();

            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }

    /**
     * A site without anything saved, no environment, no client kept.
     */
    function freshSite(): void
    {
        $GLOBALS['wp_options'] = [];
        $GLOBALS['transients'] = [];
        $GLOBALS['capabilities'] = [];
        foreach (['MEILI_HOST', 'MEILI_KEY', 'MEILI_SEARCH_KEY', 'MEILI_INDEX_PREFIX', 'MEILISCOUT_ASYNC_INDEXING'] as $name) {
            putenv($name);
        }
        forgetClients();
    }

    function forgetClients(): void
    {
        ClientFactory::reset();
        \Closure::bind(function (): void {
            self::$httpClient = null;
        }, null, ClientFactory::class)();
    }

    /**
     * No Meilisearch: nothing is configured, no client can be made.
     */
    function noMeili(): void
    {
        forgetClients();
    }
}
