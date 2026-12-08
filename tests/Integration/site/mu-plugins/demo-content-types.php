<?php

/**
 * Plugin Name: MeiliScout Démo – types de contenu
 * Description: CPT « realisation » et taxonomie « project_type » pour le site de démonstration MeiliScout.
 */

declare(strict_types=1);

add_action('init', static function (): void {
    register_post_type('realisation', [
        'labels' => [
            'name' => 'Réalisations',
            'singular_name' => 'Réalisation',
            'add_new_item' => 'Ajouter une réalisation',
            'edit_item' => 'Modifier la réalisation',
            'all_items' => 'Toutes les réalisations',
            'search_items' => 'Rechercher des réalisations',
            'not_found' => 'Aucune réalisation trouvée',
            'menu_name' => 'Réalisations',
        ],
        'public' => true,
        'has_archive' => true,
        'show_in_rest' => true,
        'menu_icon' => 'dashicons-portfolio',
        'rewrite' => ['slug' => 'realisations'],
        'supports' => ['title', 'editor', 'excerpt', 'thumbnail', 'custom-fields'],
        'taxonomies' => ['project_type'],
    ]);

    register_taxonomy('project_type', ['realisation', 'attachment'], [
        'labels' => [
            'name' => 'Types de projet',
            'singular_name' => 'Type de projet',
            'all_items' => 'Tous les types de projet',
            'edit_item' => 'Modifier le type de projet',
            'add_new_item' => 'Ajouter un type de projet',
            'search_items' => 'Rechercher des types de projet',
            'menu_name' => 'Types de projet',
        ],
        'public' => true,
        'hierarchical' => true,
        'show_in_rest' => true,
        'show_admin_column' => true,
        'rewrite' => ['slug' => 'type-de-projet'],
    ]);
});
