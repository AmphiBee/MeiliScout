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
    use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
    use Pollora\MeiliScout\Listings\Language\Languages;
    use Pollora\MeiliScout\Listings\Listings;
    use Pollora\MeiliScout\Listings\Render\Renderer;
    use Pollora\MeiliScout\Listings\Seo\SeoPolicy;
    use Pollora\MeiliScout\Services\ClientFactory;
    use Pollora\MeiliScout\Services\IndexingLogger;
    use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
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
     * The SEO rules' table in memory, as the queries of SeoRules read and write it.
     */
    final class FakeSeoRulesDb
    {
        public string $prefix = 'wp_';

        public string $last_error = '';

        public int $insert_id = 0;

        public bool $refuses = false;

        /** @var array<int, array<string, mixed>> */
        public array $rows = [];

        public function get_charset_collate(): string
        {
            return '';
        }

        public function add(string $listing, string $locale = '', string $key = '', array $fields = ['title' => 'A title']): int
        {
            $this->insert('', ['listing' => $listing, 'locale' => $locale, 'rule_key' => $key, 'specificity' => 0, 'fields' => json_encode($fields), 'updated_at' => '2026-01-02 03:04:05']);

            return $this->insert_id;
        }

        public function prepare(string $sql, mixed ...$args): string
        {
            return (string) json_encode([$sql, $args]);
        }

        public function get_results(string $query): array
        {
            if (! str_starts_with($query, '["')) {
                return array_values($this->rows);
            }

            // The prepared WHERE listing = %s, with the ORDER BY appended after it
            [, $args] = json_decode(substr($query, 0, (int) strrpos($query, ']') + 1), true);

            return array_values(array_filter($this->rows, fn (array $row): bool => $row['listing'] === $args[0]));
        }

        public function get_row(string $query): ?array
        {
            [, $args] = json_decode($query, true);

            return $this->rows[$args[0]] ?? null;
        }

        public function get_var(string $query): ?int
        {
            [, [$listing, $locale, $key]] = json_decode($query, true);

            foreach ($this->rows as $id => $row) {
                if ($row['listing'] === $listing && $row['locale'] === $locale && $row['rule_key'] === $key) {
                    return $id;
                }
            }

            return null;
        }

        public function insert(string $table, array $data): int|false
        {
            if ($this->refuses) {
                return false;
            }

            $this->insert_id = $this->rows === [] ? 1 : max(array_keys($this->rows)) + 1;
            $this->rows[$this->insert_id] = ['id' => $this->insert_id] + $data;

            return 1;
        }

        public function update(string $table, array $data, array $where): int|false
        {
            if ($this->refuses) {
                return false;
            }

            $this->rows[$where['id']] = $data + $this->rows[$where['id']];

            return 1;
        }

        public function delete(string $table, array $where): int
        {
            $found = isset($this->rows[$where['id']]);
            unset($this->rows[$where['id']]);

            return (int) $found;
        }
    }

    /**
     * The tables the admin counts in and samples meta values from.
     */
    final class FakeContentDb
    {
        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public string $terms = 'wp_terms';

        public string $termmeta = 'wp_termmeta';

        public string $term_taxonomy = 'wp_term_taxonomy';

        /** @var array<string, array<string, list<string>>> Meta values, by table then key */
        public array $values = [];

        public int $postCount = 0;

        public int $termCount = 0;

        public function prepare(string $sql, mixed ...$args): string
        {
            return (string) json_encode([$sql, $args]);
        }

        public function get_var(string $query): int
        {
            return str_contains($query, 'wp_term_taxonomy') ? $this->termCount : $this->postCount;
        }

        public function get_results(string $query, mixed $output = null): array
        {
            return [];
        }

        public function get_col(string $query): array
        {
            [$sql, $args] = json_decode($query, true);

            return $this->values[str_contains($sql, 'wp_termmeta') ? 'term' : 'post'][$args[0]] ?? [];
        }
    }

    function contentDb(): FakeContentDb
    {
        $GLOBALS['admin_area_previous_wpdb'] = $GLOBALS['wpdb'] ?? null;

        return $GLOBALS['wpdb'] = new FakeContentDb;
    }

    /**
     * A new indexing log in a directory of its own, as WordPress's uploads.
     */
    function freshLogs(): string
    {
        $directory = sys_get_temp_dir().'/ms-admin-'.bin2hex(random_bytes(6));
        mkdir($directory);
        \wpStub('wp_upload_dir', ['basedir' => $directory]);
        \wpStub('wp_mkdir_p', fn (string $path): bool => is_dir($path) || mkdir($path, 0777, true));
        \wpStub('wp_generate_password', str_repeat('a', 32));
        forgetLogger();

        return $directory;
    }

    function forgetLogger(?string $directory = null): void
    {
        \Closure::bind(function (): void {
            self::$instance = null;
        }, null, IndexingLogger::class)();

        if ($directory !== null) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($directory);
        }
    }

    /**
     * Installs the rules' table; restore $GLOBALS['wpdb'] afterwards (restoreDb()).
     */
    function seoRulesDb(): FakeSeoRulesDb
    {
        $GLOBALS['admin_area_previous_wpdb'] = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wp_options']['meiliscout_seo_rules_version'] = 1;

        return $GLOBALS['wpdb'] = new FakeSeoRulesDb;
    }

    function restoreDb(): void
    {
        // Nothing was swapped: whoever set $wpdb keeps it
        if (! array_key_exists('admin_area_previous_wpdb', $GLOBALS)) {
            return;
        }

        $GLOBALS['wpdb'] = $GLOBALS['admin_area_previous_wpdb'] ?? null;
        unset($GLOBALS['admin_area_previous_wpdb']);
        if ($GLOBALS['wpdb'] === null) {
            unset($GLOBALS['wpdb']);
        }
    }

    /**
     * A search answer, as Meilisearch writes it.
     *
     * @return array<string, mixed>
     */
    function searchAnswer(array $hits = [], array $facets = [], int $total = 0): array
    {
        return ['hits' => $hits, 'query' => '', 'processingTimeMs' => 3, 'limit' => 20, 'offset' => 0, 'estimatedTotalHits' => $total, 'facetDistribution' => $facets];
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

    /**
     * Nothing a test saved or cached is left for the next one.
     */
    function leaveSite(): void
    {
        freshSite();
        DefinitionRegistry::reset();
        SuggestRegistry::reset();
        Languages::use(null);
        Listings::forget();
        SeoPolicy::forget();
        Renderer::forgetForms();
        $GLOBALS['listings_wordpress'] = false;
        $GLOBALS['posts'] = [];
        unset($GLOBALS['wp_version'], $GLOBALS['wp_locale'], $GLOBALS['wp_rewrite']);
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
