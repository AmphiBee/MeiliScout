<?php

/**
 * The plugin's settings the integration tests run with.
 */

declare(strict_types=1);

use Pollora\MeiliScout\Config\Settings;

foreach ([
    'indexed_post_types' => ['post', 'page', 'attachment', 'realisation'],
    'indexed_taxonomies' => ['category', 'post_tag', 'project_type'],
    'indexed_meta_keys' => ['_price', 'event_date', 'client_sector', 'delivery_date', 'materials', 'gallery', 'featured'],
    'indexed_term_meta_keys' => ['position', 'color', 'aliases'],
    'non_indexable_meta_keys' => ['event_location', 'cpf'],
    'searchable_attributes' => ['post_title', 'terms.name', 'post_excerpt', 'content_text'],
    'query_integration' => ['search' => true, 'archives' => true, 'rest_search' => true, 'admin' => false],
    'term_query_integration' => ['search' => true, 'rest_search' => true, 'admin' => true],
    'realtime_indexing' => 'shutdown',
    'max_total_hits' => '10000',
    'listings_enabled' => '1',
    'listings_public_host' => (string) getenv('MEILI_HOST'),
] as $key => $value) {
    Settings::save($key, $value);
}
