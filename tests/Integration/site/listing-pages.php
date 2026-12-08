<?php

/**
 * The pages the listings are placed on, with the IDs the demo mu-plugin and the
 * tests name. Run before any other content, so the IDs are free.
 */

declare(strict_types=1);

$pages = [
    756 => ['Réalisations filtrables', 'realisations-filtrables', ''],
    757 => ['Réalisations (cartes client)', 'realisations-client', ''],
    766 => ['Réalisations (briques)', 'realisations-briques', ''],
    767 => ['Réalisations (bloc)', 'realisations-bloc', (string) file_get_contents(__DIR__.'/listing-block.html')],
];

foreach ($pages as $id => [$title, $slug, $content]) {
    $created = wp_insert_post([
        'import_id' => $id,
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => $title,
        'post_name' => $slug,
        'post_content' => wp_slash($content),
    ], true);

    if ($created !== $id) {
        WP_CLI::error("Page {$id} could not be created with its ID.");
    }
}
