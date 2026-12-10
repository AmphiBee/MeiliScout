<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms;

use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Search\SearchResult;

require_once dirname(__DIR__).'/queryClasses.php';
// sanitize_title(): left as given, unless $GLOBALS['listings_wordpress'] is on
require_once dirname(__DIR__, 2).'/Listings/wordpress.php';

/** A WP_Term_Query as terms_pre_query receives it: parsed vars, exclusions worked out. */
class ParsedTermQuery extends \WP_Term_Query
{
    public $meta_query = null;

    public $meiliscout;

    /** @var array<string, mixed> */
    protected $sql_clauses = ['where' => []];

    /**
     * @param  array<string, mixed>  $vars
     * @param  array<int|string, mixed>|null  $metaQuery
     */
    public static function with(array $vars = [], ?array $metaQuery = null, mixed $where = []): self
    {
        $query = new self;
        $query->query_vars = $vars;
        $query->meta_query = $metaQuery === null ? null : new \WP_Meta_Query($metaQuery);
        $query->sql_clauses = ['where' => $where];

        return $query;
    }
}

/**
 * A client recording each search, and answering with the hits given, one list per search.
 *
 * @param  list<list<array<string, mixed>>|\Throwable>  $answers
 * @param  list<array{index: string, q: string, params: array<string, mixed>}>|null  $searches
 */
function termClient($test, array $answers, ?array &$searches = null, int $total = 0): Client
{
    $searches = [];
    $stub = fn (string $class) => (fn () => $this->createStub($class))->call($test);
    $client = $stub(Client::class);
    $client->method('index')->willReturnCallback(function (string $uid) use ($stub, &$answers, &$searches, $total): Indexes {
        $index = $stub(Indexes::class);
        $index->method('search')->willReturnCallback(function ($q, $params) use ($uid, &$answers, &$searches, $total): SearchResult {
            $searches[] = ['index' => $uid, 'q' => $q, 'params' => $params];
            $hits = array_shift($answers) ?? [];

            if ($hits instanceof \Throwable) {
                throw $hits;
            }

            return new SearchResult(['hits' => $hits, 'hitsPerPage' => 0, 'page' => 1, 'totalHits' => $total, 'totalPages' => 1, 'processingTimeMs' => 1, 'query' => (string) $q]);
        });

        return $index;
    });

    return $client;
}

/** WordPress terms have a count, which the suite's stand-in leaves out. */
class CountedTerm extends \WP_Term
{
    public int $count = 0;
}

/** A term as the taxonomies index returns it, and as get_term() would load it. */
function termHit(int $id, int $parent = 0, int $count = 1, int $treeCount = 0): array
{
    return ['term_id' => $id, 'term_taxonomy_id' => $id + 100, 'parent' => $parent, 'count' => $count, 'tree_count' => $treeCount, 'taxonomy' => 'category', 'slug' => "term-{$id}"];
}

/** Makes get_term() load the terms of the database; the ids listed as deleted are gone. */
function databaseTerms(int ...$deleted): void
{
    wpStub('get_term', function (int $id) use ($deleted): ?\WP_Term {
        if (in_array($id, $deleted, true)) {
            return null;
        }

        $term = new CountedTerm;
        $term->term_id = $id;
        $term->term_taxonomy_id = $id + 100;
        $term->name = "Term {$id}";
        $term->slug = "term-{$id}";
        $term->parent = $id > 1 ? 1 : 0;
        $term->taxonomy = 'category';
        $term->count = 1;

        return $term;
    });
}

/**
 * A $wpdb answering the rows given, and recording what was prepared.
 *
 * @param  list<object>  $rows
 * @param  list<string>  $column
 */
function termDatabase(array $rows = [], array $column = []): object
{
    return new class($rows, $column)
    {
        public string $posts = 'wp_posts';

        public string $term_taxonomy = 'wp_term_taxonomy';

        /** @var list<array<int, mixed>> */
        public array $prepared = [];

        public function __construct(private array $rows, private array $column) {}

        public function prepare(string $query, mixed ...$args): string
        {
            $this->prepared[] = [$query, ...$args];

            return $query;
        }

        public function get_results(string $query): array
        {
            return $this->rows;
        }

        public function get_col(string $query): array
        {
            return $this->column;
        }
    };
}

/** A taxonomy of the types given, as get_taxonomy() returns one. */
function postTaxonomy(string ...$types): \WP_Taxonomy
{
    $taxonomy = new \WP_Taxonomy;
    $taxonomy->object_type = $types === [] ? ['post'] : $types;

    return $taxonomy;
}

function postRow(int $id, string $type = 'post', string $status = 'publish'): object
{
    return (object) ['ID' => (string) $id, 'post_type' => $type, 'post_status' => $status];
}
