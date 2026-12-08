<?php

/**
 * Plugin Name: MeiliScout listings demo
 * Description: Declares the demo's listings (phase 1 of the front listings module).
 */

declare(strict_types=1);

/**
 * The demo page, or its translation in the current language (Polylang, WPML).
 */
function meiliscout_demo_is_page(int $id): bool
{
    $ids = [$id];
    if (function_exists('pll_get_post')) {
        $ids[] = (int) pll_get_post($id);
    }
    $ids[] = (int) apply_filters('wpml_object_id', $id, 'page', true);

    return is_page(array_filter($ids));
}

add_action('init', function (): void {
    if (! function_exists('meiliscout_register_listing')) {
        return;
    }
    meiliscout_register_listing('realisations', [
        'post_types' => ['realisation'],
        'per_page' => 6,
        'route' => ['page' => 756],
        'facets' => [
            'type' => ['source' => 'taxonomy:project_type', 'label' => 'Type de projet', 'limit' => 3, 'path' => ['fr' => 'type', 'en' => 'kind']],
            'secteur' => ['source' => 'meta:client_sector', 'label' => 'Secteur', 'limit' => 5, 'search' => true],
            'materiau' => ['source' => 'meta:materials', 'logic' => 'and', 'label' => 'Matériaux'],
            'chef' => ['source' => 'author', 'label' => 'Chef de projet'],
            'annee' => ['source' => 'date', 'label' => 'Année', 'display' => 'chips'],
            'periode' => ['source' => 'date', 'type' => 'range', 'label' => 'Période'],
            'prix' => ['source' => 'meta:_price', 'type' => 'range', 'label' => 'Prix'],
        ],
        'sorts' => [
            'recent' => ['label' => 'Les plus récents', 'orderby' => 'date', 'order' => 'DESC'],
            'prix' => ['label' => 'Prix croissant', 'orderby' => 'meta_value_num', 'meta_key' => '_price', 'order' => 'ASC'],
        ],
    ]);
    // The same listing, cards rendered by the client (transport C)
    meiliscout_register_listing('realisations-client', [
        'post_types' => ['realisation'],
        'per_page' => 6,
        'transport' => 'client',
        'apply' => 'button',
        'route' => ['page' => 757],
        'public_metas' => ['_price', 'client_sector'],
        'client_card' => '<article class="meiliscout-card"><h3 class="meiliscout-card__title"><a data-wp-bind--href="context.hit.url" data-wp-text="context.hit.title"></a></h3>'
                .'<p class="meiliscout-card__meta"><time data-wp-bind--datetime="context.hit.date" data-wp-text="context.hit.dateLabel"></time> · <span data-wp-text="context.hit.metas.client_sector"></span> · <span data-wp-text="context.hit.metas._price"></span> €</p>'
                .'<p class="meiliscout-card__excerpt" data-wp-text="context.hit.excerpt"></p></article>',
        'facets' => [
            'type' => ['source' => 'taxonomy:project_type', 'label' => 'Type de projet'],
            'secteur' => ['source' => 'meta:client_sector', 'label' => 'Secteur'],
            'annee' => ['source' => 'date', 'label' => 'Année'],
            'periode' => ['source' => 'date', 'type' => 'range', 'label' => 'Période'],
            'prix' => ['source' => 'meta:_price', 'type' => 'range', 'label' => 'Prix'],
        ],
        'sorts' => [
            'recent' => ['label' => 'Les plus récents', 'orderby' => 'date', 'order' => 'DESC'],
            'prix' => ['label' => 'Prix croissant', 'orderby' => 'meta_value_num', 'meta_key' => '_price', 'order' => 'ASC'],
        ],
    ]);
});
add_filter('the_content', function ($content) {
    if (meiliscout_demo_is_page(757) && in_the_loop() && is_main_query()) {
        return $content.meiliscout_get_listing('realisations-client');
    }

    return $content;
});
add_filter('the_content', fn ($content) => meiliscout_demo_is_page(756) && in_the_loop() && is_main_query() ? $content.meiliscout_get_listing('realisations') : $content);

// The developer mode: the listing's parts placed one by one (the realisations listing, page 766)
add_filter('the_content', function ($content) {
    if (! meiliscout_demo_is_page(766) || ! in_the_loop() || ! is_main_query()) {
        return $content;
    }

    $id = 'realisations-briques';

    return $content
        .'<div class="alignwide" style="display:grid;grid-template-columns:minmax(14rem,18rem) minmax(0,1fr);gap:2.5rem;align-items:start;max-width:min(1340px,100%);margin-inline:auto">'
        .'<aside>'.meiliscout_get_listing_part($id, 'search').meiliscout_get_listing_part($id, 'facets').meiliscout_get_listing_part($id, 'apply').'</aside>'
        .'<main><div style="display:flex;flex-wrap:wrap;gap:1rem;align-items:center;justify-content:space-between;margin-block-end:1rem">'
        .meiliscout_get_listing_part($id, 'total').meiliscout_get_listing_part($id, 'sort').'</div>'
        .meiliscout_get_listing_part($id, 'active').meiliscout_get_listing_part($id, 'reset')
        .meiliscout_get_listing_part($id, 'results').meiliscout_get_listing_part($id, 'pagination').'</main></div>';
});

add_action('init', function (): void {
    if (function_exists('meiliscout_register_listing')) {
        meiliscout_register_listing('realisations-briques', [
            'post_types' => ['realisation'],
            'per_page' => 6,
            'route' => ['page' => 766],
            'facets' => [
                'type' => ['source' => 'taxonomy:project_type', 'label' => 'Type de projet', 'limit' => 3, 'path' => 'type'],
                'secteur' => ['source' => 'meta:client_sector', 'label' => 'Secteur'],
                'prix' => ['source' => 'meta:_price', 'type' => 'range', 'label' => 'Prix'],
                'phare' => ['source' => 'meta:featured', 'type' => 'boolean', 'label' => 'Projets phares seulement'],
            ],
            'sorts' => [
                'recent' => ['label' => 'Les plus récents', 'orderby' => 'date', 'order' => 'DESC'],
                'prix' => ['label' => 'Prix croissant', 'orderby' => 'meta_value_num', 'meta_key' => '_price', 'order' => 'ASC'],
            ],
            'card' => fn (WP_Post $post): string => sprintf('<article class="meiliscout-card"><h3><a href="%s">%s</a></h3><p>%s €</p></article>', esc_url(get_permalink($post)), esc_html(get_the_title($post)), esc_html((string) get_post_meta($post->ID, '_price', true))),
        ]);
    }
});

// The listings' UI kit (/?meiliscout-ui-kit) for anyone on this local demo, signed in or not
add_filter('meiliscout/listings/ui_kit', fn (): bool => defined('WP_DEBUG') && WP_DEBUG);
