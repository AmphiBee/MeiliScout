<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Meilisearch\Client;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\DocumentsResults;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ApiException;
use Nyholm\Psr7\Response;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Indexables\TaxonomyIndexable;
use Pollora\MeiliScout\Services\AbstractSingleIndexer;
use Pollora\MeiliScout\Services\ActivityLog;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexingLogger;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\MetaValueFlags;
use Pollora\MeiliScout\Services\SearchFallbacks;

// The shape $wpdb->get_results() is asked for, as WordPress defines it
defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

const INDEXING_GLOBALS = ['wp_options', 'transients', 'cron', 'actions', 'posts', 'terms', 'site_posts', 'tax_terms', 'ancestors', 'revisions', 'doing_action', 'wpdb', 'wp_object_cache'];

const INDEXING_ENV = ['MEILI_HOST', 'MEILI_KEY', 'MEILI_SEARCH_KEY', 'MEILI_INDEX_PREFIX', 'MEILISCOUT_ASYNC_INDEXING'];

/**
 * A request that starts from nothing: no option, no connection, no static cache.
 * What the process had is kept for restoreIndexingState().
 */
function freshIndexingState(): void
{
    $GLOBALS['indexing_state_before'] = [
        'globals' => array_intersect_key($GLOBALS, array_flip(INDEXING_GLOBALS)),
        'env' => array_combine(INDEXING_ENV, array_map(getenv(...), INDEXING_ENV)),
    ];

    foreach (INDEXING_GLOBALS as $name) {
        $GLOBALS[$name] = [];
    }

    $GLOBALS['doing_action'] = null;
    unset($GLOBALS['wpdb'], $GLOBALS['wp_object_cache']);
    array_map(putenv(...), INDEXING_ENV);
    forgetIndexingStatics();
}

/**
 * Gives back the globals and the environment other test files may rely on.
 */
function restoreIndexingState(): void
{
    ['globals' => $globals, 'env' => $env] = $GLOBALS['indexing_state_before'];
    unset($GLOBALS['indexing_state_before']);

    foreach (INDEXING_GLOBALS as $name) {
        unset($GLOBALS[$name]);
    }

    foreach ($globals as $name => $value) {
        $GLOBALS[$name] = $value;
    }

    foreach ($env as $name => $value) {
        putenv($value === false ? $name : "{$name}={$value}");
    }

    forgetIndexingStatics();
}

function forgetIndexingStatics(): void
{
    ClientFactory::reset();
    AbstractSingleIndexer::clearIndexCache();
    ActivityLog::reset();
    MetaValueFlags::reset();
    SearchFallbacks::reset();
    (new \ReflectionProperty(IndexNames::class, 'redirects'))->setValue(null, []);
    (new \ReflectionProperty(IndexingLogger::class, 'instance'))->setValue(null, null);
}

function inject(object $target, string $property, mixed $value): void
{
    (new \ReflectionProperty($target, $property))->setValue($target, $value);
}

function meiliError(int $status): ApiException
{
    return new ApiException(new Response($status), ['message' => "HTTP {$status}", 'code' => 'error']);
}

/**
 * A Meilisearch instance holding these indexes; every write is kept in $calls, in order.
 *
 * @param  list<string>  $existing  Indexes that exist at first
 * @param  array<string, \Throwable>  $failures  "method" or "method:index" => what it throws
 * @param  list<array<string, mixed>>  $documents  What getDocuments() lists
 */
function fakeEngine($test, ?array &$calls = null, array $existing = [], array $failures = [], array $documents = []): Client
{
    $calls = [];
    $mock = fn (string $class) => (fn () => $this->createMock($class))->call($test);

    $fail = static function (string $method, string $index) use ($failures): void {
        $failure = $failures["{$method}:{$index}"] ?? $failures[$method] ?? null;

        if ($failure !== null) {
            throw $failure;
        }
    };

    $indexes = [];
    $index = function (string $name) use (&$indexes, &$calls, $mock, $fail, $documents): Indexes {
        if (isset($indexes[$name])) {
            return $indexes[$name];
        }

        $double = $mock(Indexes::class);

        foreach (['addDocuments' => 'add', 'updateSettings' => 'settings', 'deleteDocuments' => 'deleteMany', 'deleteDocument' => 'delete'] as $method => $label) {
            $double->method($method)->willReturnCallback(function (mixed $argument) use (&$calls, $fail, $method, $label, $name): array {
                $fail($method, $name);
                $calls[] = [$label, $name, $argument];

                return [];
            });
        }

        $double->method('getDocuments')->willReturnCallback(function (DocumentsQuery $query) use ($documents, $fail, $name): DocumentsResults {
            $fail('getDocuments', $name);

            return new DocumentsResults(['results' => $documents, 'offset' => 0, 'limit' => 1000, 'total' => count($documents)]);
        });

        return $indexes[$name] = $double;
    };

    $client = $mock(Client::class);
    $client->method('index')->willReturnCallback($index);
    $client->method('getIndex')->willReturnCallback(function (string $name) use (&$existing, $fail, $index): Indexes {
        $fail('getIndex', $name);

        if (! in_array($name, $existing, true)) {
            throw meiliError(404);
        }

        return $index($name);
    });
    $client->method('createIndex')->willReturnCallback(function (string $name, array $options = []) use (&$calls, &$existing, $fail): array {
        $fail('createIndex', $name);
        $calls[] = ['create', $name, $options];
        $existing[] = $name;

        return [];
    });
    $client->method('deleteIndex')->willReturnCallback(function (string $name) use (&$calls, &$existing, $fail): array {
        $fail('deleteIndex', $name);
        $calls[] = ['drop', $name];
        $existing = array_values(array_diff($existing, [$name]));

        return [];
    });
    $client->method('swapIndexes')->willReturnCallback(function (array $pairs) use (&$calls): array {
        $calls[] = ['swap', $pairs];

        return [];
    });

    return $client;
}

/**
 * The calls of one kind, without their label.
 *
 * @param  list<array<int, mixed>>  $calls
 * @return list<array<int, mixed>>
 */
function callsOf(array $calls, string $label): array
{
    return array_values(array_map(
        static fn (array $call): array => array_slice($call, 1),
        array_filter($calls, static fn (array $call): bool => $call[0] === $label)
    ));
}

/**
 * A database that keeps the queries it is asked, with their values, and answers what it was given.
 */
function fakeWpdb(array $results = [], array $columns = [], array $variables = []): object
{
    return $GLOBALS['wpdb'] = new class($results, $columns, $variables)
    {
        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public string $terms = 'wp_terms';

        public string $termmeta = 'wp_termmeta';

        public string $term_taxonomy = 'wp_term_taxonomy';

        public string $term_relationships = 'wp_term_relationships';

        /** @var list<array{sql: string, values: array<int, mixed>}> */
        public array $queries = [];

        public function __construct(private array $results, private array $columns, private array $variables) {}

        public function prepare(string $sql, mixed ...$values): string
        {
            $this->queries[] = ['sql' => (string) preg_replace('/\s+/', ' ', $sql), 'values' => $values];

            return $sql;
        }

        public function get_results(string $sql, string $output = 'OBJECT'): array
        {
            return array_shift($this->results) ?? [];
        }

        public function get_col(string $sql): array
        {
            return array_shift($this->columns) ?? [];
        }

        public function get_var(string $sql): mixed
        {
            return array_shift($this->variables);
        }
    };
}

/**
 * Posts as the index takes them, without reading the database.
 */
class PlainPosts extends PostIndexable
{
    /** @var list<list<int>> Ids given to preloadBatchData(), batch by batch */
    public array $preloaded = [];

    /** @var list<array{?int, ?int}> */
    public array $asked = [];

    /**
     * @param  list<mixed>  $items
     * @param  list<int>  $unreadable  Ids whose formatting fails
     */
    public function __construct(public array $items = [], private array $unreadable = []) {}

    public function getItems(?int $offset = null, ?int $limit = null): iterable
    {
        $this->asked[] = [$offset, $limit];

        return $this->items;
    }

    public function getIndexSettings(): array
    {
        return ['filterableAttributes' => ['post_status']];
    }

    public function preloadBatchData(array $posts): void
    {
        $this->preloaded[] = array_map(static fn (\WP_Post $post): int => $post->ID, $posts);
    }

    public function formatForIndexing(mixed $item): array
    {
        if (in_array($item->ID, $this->unreadable, true)) {
            throw new \RuntimeException('unreadable meta');
        }

        return ['ID' => $item->ID, 'post_title' => $item->post_title];
    }
}

/**
 * Terms as the index takes them, without reading the database.
 */
class PlainTerms extends TaxonomyIndexable
{
    /** @var list<list<int>> */
    public array $preloaded = [];

    public int $cleared = 0;

    /**
     * @param  list<mixed>  $items
     * @param  list<int>  $unreadable
     */
    public function __construct(public array $items = [], private array $unreadable = []) {}

    public function getItems(?int $offset = null, ?int $limit = null): iterable
    {
        return $this->items;
    }

    public function getIndexSettings(): array
    {
        return ['filterableAttributes' => ['taxonomy']];
    }

    public function preloadBatchData(array $terms): void
    {
        $this->preloaded[] = array_map(static fn (\WP_Term $term): int => $term->term_id, $terms);
    }

    public function clearBatchData(): void
    {
        $this->cleared++;
    }

    public function formatForIndexing(mixed $item): array
    {
        if (in_array($item->term_id, $this->unreadable, true)) {
            throw new \RuntimeException('unreadable meta');
        }

        return ['term_id' => $item->term_id, 'name' => $item->name];
    }
}

function aTerm(int $id, string $taxonomy = 'category', string $name = '', int $parent = 0): \WP_Term
{
    $term = new \WP_Term;
    $term->term_id = $id;
    $term->term_taxonomy_id = $id + 1000;
    $term->taxonomy = $taxonomy;
    $term->name = $name !== '' ? $name : "Term {$id}";
    $term->slug = "term-{$id}";
    $term->parent = $parent;

    return $term;
}
