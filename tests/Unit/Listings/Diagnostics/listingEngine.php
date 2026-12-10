<?php

declare(strict_types=1);

// A listing really run (ListingQuery) against a faked Meilisearch, for the probes, parity and bench.

namespace Pollora\MeiliScout\Tests\SeoArea;

// ListingQuery sorts a facet's values with remove_accents(), declared there
require_once dirname(__DIR__).'/standIns.php';

/**
 * Meilisearch counting these values in every search, and holding that many posts.
 *
 * @param  array<string, array<int|string, int>>  $distribution  By field
 */
function listingEngine(array $distribution, int $total = 0): \ArrayObject
{
    // The names the client transport writes dates with
    $GLOBALS['wp_locale'] = (object) ['month' => [], 'month_abbrev' => [], 'weekday' => [], 'weekday_abbrev' => [], 'meridiem' => []];
    wpStub('get_terms', fn (array $args): array => array_values(array_filter(
        $GLOBALS['terms'] ?? [],
        fn (\WP_Term $term): bool => $term->taxonomy === $args['taxonomy'] && in_array($term->term_id, $args['include'], true)
    )));

    return meilisearch(fn (string $method, string $path, ?array $body) => ['results' => array_map(
        fn (array $query): array => ['indexUid' => $query['indexUid']] + searchAnswer(array_intersect_key($distribution, array_flip($query['facets'] ?? [])), $total),
        $body['queries']
    )]);
}
