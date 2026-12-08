<?php

/**
 * Polylang on the demo (phase 6 of the front listings): French by default
 * without a prefix, English under /en/; réalisations and project types
 * translatable; the listing pages, the project types and 20 réalisations
 * translated. Run by seed.sh.
 */

declare(strict_types=1);

if (! function_exists('PLL')) {
    WP_CLI::error('Activate Polylang first: wp plugin activate polylang');
}

$model = PLL()->model;
foreach ([['Français', 'fr', 'fr_FR', 0], ['English', 'en', 'en_US', 1]] as [$name, $slug, $locale, $order]) {
    if (! $model->get_language($slug)) {
        $model->add_language(['name' => $name, 'slug' => $slug, 'locale' => $locale, 'rtl' => 0, 'term_group' => $order, 'flag' => $slug === 'en' ? 'gb' : 'fr']);
    }
}

// Polylang keeps its options in an object saved at shutdown: set them through it
$o = PLL()->options;
foreach (['default_lang' => 'fr', 'hide_default' => true, 'force_lang' => 1, 'rewrite' => true, 'post_types' => ['realisation'], 'taxonomies' => ['project_type']] as $k => $v) {
    $o->set($k, $v);
}
$o->save();
$model->clean_languages_cache();

// Everything in French
foreach (get_posts(['post_type' => ['post', 'page', 'realisation'], 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'lang' => '']) as $id) {
    if (! pll_get_post_language($id)) {
        pll_set_post_language($id, 'fr');
    }
}
foreach (get_terms(['taxonomy' => ['category', 'post_tag', 'project_type'], 'hide_empty' => false, 'lang' => '']) as $term) {
    if (! pll_get_term_language($term->term_id)) {
        pll_set_term_language($term->term_id, 'fr');
    }
}

// Project types in English
$types = ['refonte' => ['Redesign', 'redesign'], 'site-vitrine' => ['Showcase site', 'showcase-site'], 'boutique-woocommerce' => ['WooCommerce store', 'woocommerce-store'], 'application-web' => ['Web application', 'web-application'], 'site-e-commerce' => ['E-commerce site', 'ecommerce-site'], 'boutique-shopify' => ['Shopify store', 'shopify-store']];
$english = [];
foreach ($types as $frSlug => [$name, $slug]) {
    $fr = get_term_by('slug', $frSlug, 'project_type');
    $en = get_term_by('slug', $slug, 'project_type');
    if (! $en) {
        $created = wp_insert_term($name, 'project_type', ['slug' => $slug]);
        $en = get_term($created['term_id'], 'project_type');
    }
    pll_set_term_language($en->term_id, 'en');
    pll_save_term_translations(['fr' => $fr->term_id, 'en' => $en->term_id]);
    $english[$fr->term_id] = $en->term_id;
}

// The listing pages in English
foreach ([756 => ['Filterable projects', 'filterable-projects'], 766 => ['Projects, part by part', 'projects-parts'], 767 => ['Projects (block)', 'projects-block']] as $frId => [$title, $slug]) {
    $enId = pll_get_post($frId, 'en');
    if (! $enId) {
        $source = get_post($frId);
        $enId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => $slug, 'post_content' => wp_slash($source->post_content)]);
        pll_set_post_language($enId, 'en');
        pll_save_post_translations(['fr' => $frId, 'en' => $enId]);
    }
    WP_CLI::log("Page $frId: English $enId (".get_permalink($enId).')');
}

// 20 réalisations in English, with their metas and translated types
$count = 0;
foreach (get_posts(['post_type' => 'realisation', 'numberposts' => 20, 'orderby' => 'ID', 'order' => 'ASC', 'lang' => 'fr']) as $post) {
    if (pll_get_post($post->ID, 'en')) {
        continue;
    }
    $enId = wp_insert_post([
        'post_type' => 'realisation',
        'post_status' => 'publish',
        'post_title' => 'Project: '.$post->post_title,
        'post_content' => wp_slash('English version. '.$post->post_content),
        'post_date' => $post->post_date,
    ]);
    pll_set_post_language($enId, 'en');
    pll_save_post_translations(['fr' => $post->ID, 'en' => $enId]);
    foreach (get_post_meta($post->ID) as $key => $values) {
        foreach ($values as $value) {
            add_post_meta($enId, $key, maybe_unserialize($value));
        }
    }
    $terms = wp_get_object_terms($post->ID, 'project_type', ['fields' => 'ids']);
    wp_set_object_terms($enId, array_values(array_filter(array_map(fn ($id) => $english[$id] ?? null, $terms))), 'project_type');
    $count++;
}
WP_CLI::log("$count réalisations translated.");

flush_rewrite_rules();
WP_CLI::success('Polylang ready: fr (default, no prefix), en (/en/). Run a full indexation.');
