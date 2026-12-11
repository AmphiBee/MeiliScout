<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Query;

use Meilisearch\Client;
use Meilisearch\Search\SearchResult;
use Pollora\MeiliScout\Geo\GeoArea;
use Pollora\MeiliScout\Geo\GeoDistances;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Query\Builders\FieldsBuilder;
use Pollora\MeiliScout\Query\Builders\PaginationBuilder;
use Pollora\MeiliScout\Search\SearchWeights;
use Pollora\MeiliScout\Search\WeightedSearch;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Services\MeilisearchUnavailableException;
use Pollora\MeiliScout\Services\SearchFallbacks;
use WP_Post;
use WP_Query;

/**
 * Serves from Meilisearch the WP_Query that ask for it (use_meilisearch), or that the settings cover (AutoIntegration).
 *
 * Translate or fall back: a query is answered by Meilisearch only when every
 * argument it has is translated faithfully. Otherwise MySQL runs it, and the
 * reason is recorded, rather than Meilisearch returning other posts than
 * MySQL would. Meilisearch returns ids; the posts are loaded from the
 * database, so that they are the very objects MySQL would have given.
 *
 * What happened is on the query, in $query->meiliscout: served or not, why
 * not, the search parameters, the index and the time taken.
 */
class QueryIntegration
{
    /**
     * MeiliSearch client instance.
     */
    private readonly ?Client $client;

    /**
     * Initializes the MeiliSearch client and sets up the WordPress filter hooks.
     *
     * @param  MeiliQueryBuilder  $builder  The query builder instance
     */
    public function __construct(private readonly MeiliQueryBuilder $builder)
    {
        $this->client = ClientFactory::getReadClient();

        if (! $this->client instanceof Client) {
            // Meilisearch is down: the queries asking for it run on MySQL, and are counted
            add_filter('posts_pre_query', [$this, 'countUnservedQuery'], PHP_INT_MAX, 2);

            return;
        }

        add_filter('posts_pre_query', [$this, 'interceptQuery'], PHP_INT_MAX, 2);

        // Plugins restricting the posts in SQL: their queries run on MySQL
        SqlFilters::watch();

        // WP_Query counts the posts of a query for ids itself, after posts_pre_query
        add_filter('found_posts_query', [$this, 'skipFoundRowsQuery'], PHP_INT_MAX, 2);
        add_filter('found_posts', [$this, 'foundPosts'], PHP_INT_MIN, 2);
    }

    /**
     * Answers a query from Meilisearch, or leaves it to MySQL.
     *
     * @param  array<int, mixed>|null  $posts  The posts array (null unless another plugin answered)
     * @param  WP_Query  $query  The WordPress query object
     * @return array<int, mixed>|null The posts, or null to let WordPress run the query
     */
    public function interceptQuery($posts, WP_Query $query): ?array
    {
        // A WP_Query object can run several queries
        unset($query->meiliscout);

        if ($posts !== null || ! AutoIntegration::wants($query)) {
            return $posts;
        }

        $started = microtime(true);
        $adapter = new WPQueryAdapter($query);
        $index = IndexNames::active('posts');
        $query->meiliscout = ['served' => false, 'reason' => null, 'params' => null, 'index' => $index, 'time' => null];

        try {
            $reason = QuerySupport::check($adapter);

            if ($reason !== null) {
                throw new UnsupportedQuery($reason);
            }

            $params = $this->builder->build($adapter);
        } catch (UnsupportedQuery $e) {
            return $this->fallBack($query, $e->reason);
        } catch (\Throwable $e) {
            error_log('MeiliScout: could not translate the query, falling back to MySQL: '.$e->getMessage());

            return $this->fallBack($query, 'build_error');
        }

        // Facets cost on every search: computed only for the queries that ask for them,
        // e.g. 'meilisearch_facets' => ['taxonomies.category.slug']
        $facets = $query->get('meilisearch_facets');
        if (is_array($facets) && $facets !== []) {
            $params['facets'] = array_values($facets);
        }

        // A field weighing 0 is not searched, in the hits and in their count
        $params = WeightedSearch::restrict($params, $index, $this->searchedTypes($adapter));

        $query->meiliscout['params'] = $params;

        try {
            $results = $this->searchOrKeywords($index, $params, $query);

            // The embedder failed now or earlier in the request: the search ran by keywords
            if (HybridFallback::failedBefore($params)) {
                $params = HybridFallback::keywordsOnly($params);
                $query->meiliscout['params'] = $params;
            }

            $total = $this->total($results, $index, $params, $query);
        } catch (\Throwable $throwable) {
            // Let WordPress run the query on MySQL rather than break the page
            error_log('MeiliScout: search failed, falling back to MySQL: '.$throwable->getMessage());

            return $this->fallBack($query, 'engine_error');
        }

        $hits = array_values($results->getHits());

        if (! empty($params['showRankingScore'])) {
            $query->meiliscout['ranking_scores'] = $this->rankingScores($hits);
        }

        if (isset($params['hybrid'])) {
            // 0 with hits: Meilisearch may have searched by keywords alone, its embedder failing (see docs/EMBEDDERS.md)
            $query->meiliscout['semantic_hits'] = $results->getSemanticHitCount();
        }

        $order = PhpOrder::of($adapter);

        if ($order instanceof PhpOrder) {
            // Every result is needed to put them in order
            if ($total > count($hits)) {
                return $this->fallBack($query, 'unsupported_orderby:'.$order->kind);
            }

            $hits = $this->page($order->sort($hits), $adapter);
        }

        $posts = $this->posts($hits, $query, FieldsBuilder::hydrateFromDocuments($adapter));

        $area = GeoArea::of($adapter);
        if ($area instanceof GeoArea) {
            $query->meiliscout['distances'] = GeoDistances::ofHits($hits, $area);
            $posts = GeoDistances::attach($posts, $query->meiliscout['distances']);
        }

        $this->setFoundPosts($query, $adapter, $posts, $total);

        $query->facet_distribution = $results->getFacetDistribution();
        $query->facet_raw = $results->getRaw();
        $query->meiliscout['served'] = true;
        $query->meiliscout['time'] = round((microtime(true) - $started) * 1000, 2);
        QueryLog::record($query);

        return $posts;
    }

    /**
     * Counts a query asking for Meilisearch while it cannot be reached; WordPress runs it.
     *
     * @param  array<int, mixed>|null  $posts
     * @return array<int, mixed>|null
     */
    public function countUnservedQuery($posts, WP_Query $query): ?array
    {
        unset($query->meiliscout);

        if ($posts === null && AutoIntegration::wants($query)) {
            $query->meiliscout = ['served' => false, 'reason' => SearchFallbacks::UNREACHABLE, 'params' => null, 'index' => null, 'time' => null];
            SearchFallbacks::record(SearchFallbacks::UNREACHABLE);
            QueryLog::record($query);
        }

        return $posts;
    }

    /**
     * No SELECT FOUND_ROWS() after a query for ids Meilisearch answered: it gave the total.
     */
    public function skipFoundRowsQuery(string $sql, WP_Query $query): string
    {
        return isset($query->meiliscout['found_posts']) ? '' : $sql;
    }

    /**
     * The total of a query for ids Meilisearch answered, for the other found_posts filters to start from.
     */
    public function foundPosts(int|string $found, WP_Query $query): int|string
    {
        return $query->meiliscout['found_posts'] ?? $found;
    }

    /**
     * Builds search parameters from a WordPress query.
     *
     * @param  WP_Query  $query  The WordPress query object
     * @return array<string, mixed> The search parameters for MeiliSearch
     *
     * @throws UnsupportedQuery
     */
    public function buildSearchParams(WP_Query $query): array
    {
        return $this->builder->build(new WPQueryAdapter($query));
    }

    /**
     * The client a search needs: without one the queries are not intercepted.
     *
     * @throws MeilisearchUnavailableException Caught where the search is, to run the query on MySQL
     */
    private function client(): Client
    {
        return $this->client ?? throw new MeilisearchUnavailableException('No Meilisearch client.');
    }

    private function fallBack(WP_Query $query, string $reason): null
    {
        $query->meiliscout['reason'] = $reason;
        SearchFallbacks::record($reason);
        QueryLog::record($query);

        return null;
    }

    /**
     * Meilisearch's answer; by keywords alone when the embedder of a hybrid search fails (HybridFallback).
     *
     * A fallback is noted in $query->meiliscout['hybrid_fallback'], and counted once per query.
     *
     * @param  array<string, mixed>  $params
     */
    private function searchOrKeywords(string $index, array $params, WP_Query $query): SearchResult
    {
        if (HybridFallback::failedBefore($params)) {
            return $this->searchByKeywords($index, $params, $query, 'failed_before');
        }

        try {
            return $this->search($index, $params, $query);
        } catch (\Throwable $throwable) {
            if (! HybridFallback::applies($params, $throwable)) {
                throw $throwable;
            }

            error_log('MeiliScout: the hybrid search failed, searching by keywords: '.$throwable->getMessage());
            HybridFallback::remember($params);

            return $this->searchByKeywords($index, $params, $query, HybridFallback::reason($throwable));
        }
    }

    /**
     * @param  array<string, mixed>  $params  The hybrid search
     */
    private function searchByKeywords(string $index, array $params, WP_Query $query, string $reason): SearchResult
    {
        $results = $this->search($index, HybridFallback::keywordsOnly($params), $query);

        if (! isset($query->meiliscout['hybrid_fallback'])) {
            $query->meiliscout['hybrid_fallback'] = $reason;
            SearchFallbacks::record(SearchFallbacks::HYBRID_FALLBACK);
        }

        return $results;
    }

    /**
     * The ranking score of each post, by id.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return array<int, float>
     */
    private function rankingScores(array $hits): array
    {
        $scores = [];

        foreach ($hits as $hit) {
            if (isset($hit['ID'], $hit['_rankingScore'])) {
                $scores[(int) $hit['ID']] = (float) $hit['_rankingScore'];
            }
        }

        return $scores;
    }

    /**
     * Meilisearch's answer, or the one a query of the same request already had (SearchMemo).
     *
     * @param  array<string, mixed>  $params
     */
    private function search(string $index, array $params, WP_Query $query): SearchResult
    {
        $weighted = $this->searchWeighted($index, $params, $query);

        if ($weighted instanceof SearchResult) {
            return $weighted;
        }

        $memoized = false;
        $answer = SearchMemo::remember($index, $params, function () use ($index, $params): SearchResult {
            $q = $params['q'] ?? '';
            unset($params['q']);

            return $this->client()->index($index)->search($q, $params);
        }, $memoized);

        if ($memoized) {
            $query->meiliscout['memo'] = ($query->meiliscout['memo'] ?? 0) + 1;
        }

        return $answer;
    }

    /**
     * A search by relevance over fields of several weights (WeightedSearch), noted in
     * $query->meiliscout['weighted']; null when the search is an ordinary one, or Meilisearch refused it.
     *
     * @param  array<string, mixed>  $params
     */
    private function searchWeighted(string $index, array $params, WP_Query $query): ?SearchResult
    {
        $adapter = new WPQueryAdapter($query);
        $types = $this->searchedTypes($adapter);

        // An order applied in PHP is not relevance either
        if (PhpOrder::of($adapter) instanceof PhpOrder || ! WeightedSearch::applies([...$params, 'index' => $index], $types)) {
            return null;
        }

        // search_columns may leave a single weight: nothing to merge then
        $queries = WeightedSearch::queries($index, $params, $types);

        if (count($queries) < 2) {
            return null;
        }

        try {
            $memoized = false;
            $answer = SearchMemo::remember(
                $index,
                [...$params, 'weighted' => $queries],
                fn (): SearchResult => WeightedSearch::run($this->client(), $index, $params, $types),
                $memoized
            );
        } catch (\Throwable $throwable) {
            error_log('MeiliScout: the weighted search failed, searching without weights: '.$throwable->getMessage());

            return null;
        }

        if ($memoized) {
            $query->meiliscout['memo'] = ($query->meiliscout['memo'] ?? 0) + 1;
        }

        $query->meiliscout['weighted'] = count($queries);

        return $answer;
    }

    /**
     * The indexed post types a query searches.
     *
     * @return list<string>
     */
    private function searchedTypes(WPQueryAdapter $query): array
    {
        $types = QueryVars::postTypes($query);
        $indexed = SearchWeights::indexedTypes();

        return $types === 'any' ? $indexed : array_values(array_intersect((array) $types, $indexed));
    }

    /**
     * The exact number of results; counted apart when paging by offset gave an estimate.
     *
     * @param  array<string, mixed>  $params
     */
    private function total(SearchResult $results, string $index, array $params, WP_Query $query): int
    {
        if (isset($params['hitsPerPage'])) {
            return (int) $results->getTotalHits();
        }

        if (! empty($query->get('no_found_rows'))) {
            return 0;
        }

        $count = array_diff_key($params, array_flip(['limit', 'offset', 'sort', 'attributesToRetrieve', 'facets']));
        // With no hit asked for, Meilisearch skips the semantic search and counts by keywords only
        $hitsPerPage = isset($count['hybrid']) ? 1 : 0;

        return (int) $this->searchOrKeywords($index, [...$count, 'hitsPerPage' => $hitsPerPage, 'page' => 1], $query)->getTotalHits();
    }

    /**
     * The page asked for, out of every result put in order.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return list<array<string, mixed>>
     */
    private function page(array $hits, WPQueryAdapter $query): array
    {
        if (QueryVars::isUnpaged($query)) {
            return $hits;
        }

        $postsPerPage = PaginationBuilder::postsPerPage($query);
        $offset = $query->get('offset');
        $start = is_numeric($offset) ? abs((int) $offset) : (max(1, abs((int) $query->get('paged', 1))) - 1) * $postsPerPage;

        return array_slice($hits, $start, $postsPerPage);
    }

    /**
     * The posts, in the shape the query asked for.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return array<int, mixed>
     */
    private function posts(array $hits, WP_Query $query, bool $fromDocuments): array
    {
        $fields = $query->get('fields');

        if ($fields === 'ids') {
            return array_map(static fn (array $hit): int => (int) $hit['ID'], $hits);
        }

        if ($fields === 'id=>parent') {
            return array_map(static fn (array $hit): \stdClass => (object) ['ID' => (int) $hit['ID'], 'post_parent' => (int) ($hit['post_parent'] ?? 0)], $hits);
        }

        if ($fromDocuments) {
            return array_map(static fn (array $hit): WP_Post => new WP_Post((object) $hit), $hits);
        }

        $ids = array_map(static fn (array $hit): int => (int) $hit['ID'], $hits);

        if ($ids === []) {
            return [];
        }

        _prime_post_caches($ids, (bool) $query->get('update_post_term_cache', true), (bool) $query->get('update_post_meta_cache', true));

        $statuses = PostIndexable::queryableStatuses();
        $posts = [];

        foreach ($ids as $id) {
            $post = get_post($id);

            // The index may lag behind: a post deleted or unpublished since is not returned
            if ($post instanceof WP_Post && in_array($post->post_status, $statuses, true)) {
                $posts[] = $post;
            }
        }

        return $posts;
    }

    /**
     * found_posts and max_num_pages, as WP_Query::set_found_posts() sets them.
     *
     * For a query for ids, WordPress calls set_found_posts() itself after
     * posts_pre_query: the total is handed to it through the found_posts filter.
     *
     * @param  array<int, mixed>  $posts
     */
    private function setFoundPosts(WP_Query $query, WPQueryAdapter $adapter, array $posts, int $total): void
    {
        $query->found_posts = 0;
        $query->max_num_pages = 0;

        if (! empty($query->get('no_found_rows')) || $posts === []) {
            return;
        }

        $hasLimits = ! QueryVars::isUnpaged($adapter);

        if (! $hasLimits && $total > count($posts)) {
            error_log(sprintf('MeiliScout: a query for all posts stopped at %d of %d results: raise the maximum number of results per query.', count($posts), $total));
        }

        $found = $hasLimits ? $total : count($posts);

        if (in_array($query->get('fields'), ['ids', 'id=>parent'], true)) {
            $query->meiliscout['found_posts'] = $found;

            return;
        }

        $query->found_posts = (int) apply_filters_ref_array('found_posts', [$found, &$query]);

        if ($hasLimits) {
            $query->max_num_pages = (int) ceil($query->found_posts / PaginationBuilder::postsPerPage($adapter));
        }
    }
}
