<?php

declare(strict_types=1);

// What the tests of the listings' SEO, of the diagnostics and of the integrations share.

namespace {
    require_once dirname(__DIR__).'/wordpress.php';

    // WordPress's constants
    defined('MINUTE_IN_SECONDS') || define('MINUTE_IN_SECONDS', 60);
    defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
    defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
    defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
    defined('ABSPATH') || define('ABSPATH', __DIR__.'/abspath/');

    if (! class_exists('WP', false)) {
        #[AllowDynamicProperties]
        class WP {}
    }
}

namespace Pollora\MeiliScout\Tests\SeoArea {

    use Nyholm\Psr7\Factory\Psr17Factory;
    use Pollora\MeiliScout\Fields\FieldRegistry;
    use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
    use Pollora\MeiliScout\Listings\Definition\ListingDefinition;
    use Pollora\MeiliScout\Listings\Language\LanguageAdapter;
    use Pollora\MeiliScout\Listings\Language\Languages;
    use Pollora\MeiliScout\Listings\Listings;
    use Pollora\MeiliScout\Listings\Query\ListingResult;
    use Pollora\MeiliScout\Listings\Seo\Adapters\Adapters;
    use Pollora\MeiliScout\Listings\Seo\SeoPolicy;
    use Pollora\MeiliScout\Listings\Seo\SeoView;
    use Pollora\MeiliScout\Listings\State\ListingState;
    use Pollora\MeiliScout\Query\QueryLog;
    use Pollora\MeiliScout\Services\ClientFactory;
    use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
    use Symfony\Component\HttpClient\MockHttpClient;
    use Symfony\Component\HttpClient\Psr18Client;
    use Symfony\Component\HttpClient\Response\MockResponse;

    const BASE = 'https://example.test/projects/';

    // The static caches of src/ these tests touch, with their value on a new request
    const STATICS = [
        DefinitionRegistry::class => ['declared' => [], 'built' => []],
        SuggestRegistry::class => ['declared' => [], 'built' => []],
        FieldRegistry::class => ['declared' => [], 'all' => null],
        Listings::class => ['results' => [], 'requests' => []],
        SeoPolicy::class => ['current' => null, 'views' => null],
        Adapters::class => ['hooked' => null],
        Languages::class => ['adapter' => null],
        ClientFactory::class => ['instance' => null, 'searchInstance' => null, 'httpClient' => null],
        QueryLog::class => ['entries' => []],
    ];

    // What the stand-ins and WordPress read: set by these tests, or left by others
    const GLOBALS_TOUCHED = [
        'wp_options', 'wpdb', 'wp', 'wp_query', 'wp_locale', 'wp_rewrite', 'sitepress', 'actions', 'transients',
        'tax_terms', 'terms', 'term_children', 'hierarchical', 'ancestors', 'posts', 'meta', 'users', 'capabilities', 'post_counts',
        'current_filter', 'current_user_id', 'doing_action', 'doing_ajax', 'is_admin', 'logged_in',
    ];

    /**
     * A clean request, to call before each test: globals kept aside, static caches emptied.
     */
    function isolate(): void
    {
        foreach (GLOBALS_TOUCHED as $name) {
            $GLOBALS['seo_area_saved'][$name] = array_key_exists($name, $GLOBALS) ? [$GLOBALS[$name]] : null;
            unset($GLOBALS[$name]);
        }

        $GLOBALS['wp_options'] = [
            'meiliscout/indexed_post_types' => ['post', 'page'],
            'meiliscout/indexed_taxonomies' => ['category', 'post_tag'],
            'meiliscout/indexed_meta_keys' => ['color', 'price', 'featured'],
        ];
        $GLOBALS['listings_wordpress'] = true;
        $GLOBALS['wp_rewrite'] = new \WP_Rewrite;
        // What the plugin logs stays out of the test run's output
        $GLOBALS['seo_area_error_log'] = (string) ini_set('error_log', '/dev/null');

        foreach (STATICS as $class => $properties) {
            foreach ($properties as $name => $empty) {
                $property = new \ReflectionProperty($class, $name);
                $GLOBALS['seo_area_statics'][] = [$property, $property->getValue()];
                $property->setValue(null, $empty);
            }
        }
    }

    /**
     * To call after each test.
     */
    function restore(): void
    {
        foreach ($GLOBALS['seo_area_statics'] ?? [] as [$property, $value]) {
            $property->setValue(null, $value);
        }
        unset($GLOBALS['seo_area_statics']);

        foreach ($GLOBALS['seo_area_saved'] ?? [] as $name => $value) {
            if ($value === null) {
                unset($GLOBALS[$name]);
            } else {
                $GLOBALS[$name] = $value[0];
            }
        }

        // Off, not "as found": the listings' own beforeEach switched it on before isolate() ran,
        // and their afterEach, which switches it off, runs before this
        $GLOBALS['listings_wordpress'] = false;
        ini_set('error_log', $GLOBALS['seo_area_error_log'] ?? '');
        unset($GLOBALS['seo_area_saved'], $GLOBALS['seo_area_error_log']);
    }

    /**
     * Meilisearch behind the real client: every request is recorded, and answered
     * by $answer(method, path, body): an array (200), an int (that status, an
     * error) or null (an empty search).
     *
     * @return \ArrayObject<int, array{method: string, path: string, body: mixed, headers: list<string>}>
     */
    function meilisearch(?callable $answer = null): \ArrayObject
    {
        $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test:7700';
        $GLOBALS['wp_options']['meiliscout/meili_key'] = 'admin-key-for-tests';

        $requests = new \ArrayObject;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer, $requests): MockResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $body = is_string($options['body'] ?? null) ? json_decode($options['body'], true) : null;

            if ($path === '/health') {
                return new MockResponse('{"status":"available"}', ['response_headers' => ['content-type' => 'application/json']]);
            }

            $requests[] = ['method' => $method, 'path' => $path, 'body' => $body, 'headers' => array_values($options['headers'] ?? [])];
            $reply = ($answer === null ? null : $answer($method, $path, $body)) ?? searchAnswer();
            $status = is_int($reply) ? $reply : 200;
            $reply = is_int($reply) ? ['message' => 'refused by the test', 'code' => 'test', 'type' => 'invalid_request', 'link' => ''] : $reply;

            return new MockResponse((string) json_encode($reply), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        });

        $psr17 = new Psr17Factory;
        (new \ReflectionProperty(ClientFactory::class, 'httpClient'))->setValue(null, new Psr18Client($http, $psr17, $psr17));

        return $requests;
    }

    /**
     * A search's answer.
     *
     * @return array<string, mixed>
     */
    function searchAnswer(array $distribution = [], int $total = 0, array $hits = []): array
    {
        return ['hits' => $hits, 'query' => '', 'processingTimeMs' => 0, 'limit' => 0, 'offset' => 0, 'estimatedTotalHits' => $total, 'facetDistribution' => $distribution];
    }

    function listing(string $id, array $args = []): ListingDefinition
    {
        DefinitionRegistry::declare($id, $args + ['post_types' => ['post']]);

        return DefinitionRegistry::get($id);
    }

    function term(int $id, string $slug, string $name, string $taxonomy = 'category', int $parent = 0): \WP_Term
    {
        $term = new \WP_Term;
        $term->term_id = $id;
        $term->slug = $slug;
        $term->name = $name;
        $term->taxonomy = $taxonomy;
        $term->parent = $parent;

        return $term;
    }

    function view(array $with = []): SeoView
    {
        return new SeoView(...($with + [
            'listing' => 'projects',
            'base' => BASE,
            'indexable' => true,
            'reason' => null,
            'url' => BASE.'page/2/',
            'canonical' => BASE.'page/2/',
            'prev' => BASE,
            'next' => BASE.'page/3/',
            'page' => 2,
            'pages' => 3,
            'total' => 14,
        ]));
    }

    /**
     * Makes a view and its result the request's, as SeoPolicy::resolve() does.
     */
    function current(?SeoView $view, ?ListingResult $result = null): void
    {
        $current = $view === null ? null : [$view, $result ?? result(listing('projects'), hits: [])];
        (new \ReflectionProperty(SeoPolicy::class, 'current'))->setValue(null, $current);
    }

    /**
     * A result whose cards come from documents (the client transport): no WP_Query.
     */
    function result(ListingDefinition $definition, ?ListingState $state = null, int $total = 0, ?array $hits = []): ListingResult
    {
        return new ListingResult($definition, $state ?? new ListingState, null, [], null, null, $hits, $total);
    }

    /**
     * The callback of a filter or an action added by add_filter().
     */
    function filterAdded(string $hook): callable
    {
        foreach (wpCalls('add_filter') as $call) {
            if ($call[0] === $hook) {
                return $call[1];
            }
        }

        throw new \RuntimeException("Nothing hooked on {$hook}");
    }

    function printed(callable $callback): string
    {
        ob_start();

        try {
            $callback();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    /**
     * A multilingual plugin with French (the request's) and English.
     */
    class TwoLanguages implements LanguageAdapter
    {
        public string $now = 'fr';

        /** @var array<int, array<string, int|null>> */
        public array $posts = [];

        /** @var array<int, array<string, \WP_Term>> */
        public array $terms = [];

        public function current(): string
        {
            return $this->now;
        }

        public function default(): string
        {
            return 'fr';
        }

        public function languages(): array
        {
            return ['fr', 'en'];
        }

        public function locale(string $language): string
        {
            return $language === 'en' ? 'en_GB' : 'fr_FR';
        }

        public function post(int $postId, string $language): ?int
        {
            return array_key_exists($language, $this->posts[$postId] ?? []) ? $this->posts[$postId][$language] : $postId;
        }

        public function postLanguage(int $postId): string
        {
            return 'fr';
        }

        public function termLanguage(\WP_Term $term): string
        {
            return 'fr';
        }

        public function translateTerm(\WP_Term $term, string $language): ?\WP_Term
        {
            return $this->terms[$term->term_id][$language] ?? null;
        }

        public function findTerm(string $slug, string $taxonomy): ?\WP_Term
        {
            return null;
        }

        public function in(string $language, callable $callback): mixed
        {
            $before = $this->now;
            $this->now = $language;

            try {
                return $callback();
            } finally {
                $this->now = $before;
            }
        }

        public function baseArgs(array $args): array
        {
            return $args;
        }

        public function boot(): void {}
    }

    /**
     * The SEO rules' table in memory, and the SQL asked of it.
     */
    class RulesTable
    {
        public string $prefix = 'wp_';

        public string $posts = 'wp_posts';

        public string $terms = 'wp_terms';

        public string $term_taxonomy = 'wp_term_taxonomy';

        public int $insert_id = 0;

        public string $last_error = '';

        public bool $refuses = false;

        /** @var array<int, array<string, mixed>> */
        public array $rows = [];

        /** @var list<string> */
        public array $sql = [];

        public function get_charset_collate(): string
        {
            return 'DEFAULT CHARACTER SET utf8mb4';
        }

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function get_var(string $sql): ?string
        {
            $this->sql[] = $sql;
            preg_match("/listing = '([^']*)' AND locale = '([^']*)' AND rule_key = '([^']*)'/", $sql, $m);

            foreach ($this->rows as $id => $row) {
                if ([$row['listing'], $row['locale'], $row['rule_key']] === [$m[1], $m[2], $m[3]]) {
                    return (string) $id;
                }
            }

            return null;
        }

        public function get_row(string $sql, string $output): ?array
        {
            $this->sql[] = $sql;

            return preg_match('/WHERE id = (\d+)/', $sql, $m) ? ($this->rows[(int) $m[1]] ?? null) : null;
        }

        public function get_results(string $sql, string $output): array
        {
            $this->sql[] = $sql;
            $listing = preg_match("/WHERE listing = '([^']*)'/", $sql, $m) ? $m[1] : null;

            return array_values(array_filter($this->rows, fn (array $row): bool => $listing === null || $row['listing'] === $listing));
        }

        public function insert(string $table, array $data): int|false
        {
            if ($this->refuses) {
                return false;
            }

            $this->insert_id = $this->rows === [] ? 1 : max(array_keys($this->rows)) + 1;
            $this->rows[$this->insert_id] = ['id' => (string) $this->insert_id] + $data;

            return 1;
        }

        public function update(string $table, array $data, array $where): int|false
        {
            if ($this->refuses) {
                return false;
            }

            if (! isset($this->rows[$where['id']])) {
                return 0;
            }

            $this->rows[$where['id']] = array_merge($this->rows[$where['id']], $data);

            return 1;
        }

        public function delete(string $table, array $where, array $format): int
        {
            $found = isset($this->rows[$where['id']]);
            unset($this->rows[$where['id']]);

            return (int) $found;
        }

        /**
         * A row as the table holds it.
         */
        public function add(int $id, string $listing, string $locale, string $key, array $fields, int $specificity = 0): void
        {
            $this->rows[$id] = [
                'id' => (string) $id,
                'listing' => $listing,
                'locale' => $locale,
                'rule_key' => $key,
                'specificity' => (string) $specificity,
                'fields' => json_encode($fields),
                'updated_at' => '2026-01-02 03:04:05',
            ];
        }
    }

    /**
     * The rules' table, installed.
     */
    function rulesTable(): RulesTable
    {
        $GLOBALS['wp_options']['meiliscout_seo_rules_version'] = 1;

        return $GLOBALS['wpdb'] = new RulesTable;
    }
}
