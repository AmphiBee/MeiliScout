<?php

/**
 * Data the query parity checks need and the generator does not make:
 * a second author, sticky posts, comments, a private post. Safe to run again.
 */

declare(strict_types=1);

$editor = get_user_by('login', 'redaction') ?: get_user_by('id', wp_insert_user([
    'user_login' => 'redaction', 'user_pass' => wp_generate_password(), 'role' => 'editor',
    'display_name' => 'Camille Rédaction', 'user_nicename' => 'camille-redaction', 'user_email' => 'redaction@example.com',
]));

$posts = get_posts(['post_type' => 'post', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'post_status' => 'publish']);

// Every 5th post to the editor; author 0 posts to the admin
foreach ($posts as $i => $id) {
    $author = $i % 5 === 0 ? $editor->ID : 1;
    if ((int) get_post_field('post_author', $id) !== $author) {
        wp_update_post(['ID' => $id, 'post_author' => $author]);
    }
}

update_option('sticky_posts', [$posts[10], $posts[42]]);

// Comments on a few posts, for orderby comment_count and the comment_count arg
foreach ([$posts[3] => 3, $posts[7] => 1, $posts[20] => 5] as $id => $count) {
    $existing = (int) get_comments(['post_id' => $id, 'count' => true]);
    for ($n = $existing; $n < $count; $n++) {
        wp_insert_comment(['comment_post_ID' => $id, 'comment_content' => "Commentaire {$n}", 'comment_approved' => 1, 'comment_author' => 'Lecteur']);
    }
}

// One private post
$private = get_page_by_path('note-interne-privee', OBJECT, 'post');
if (! $private) {
    wp_insert_post(['post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Note interne privée', 'post_name' => 'note-interne-privee', 'post_content' => 'Réservé à l’équipe. WooCommerce.']);
}

// An author, who may read only their own private posts
$reader = get_user_by('login', 'lecteur') ?: get_user_by('id', wp_insert_user([
    'user_login' => 'lecteur', 'user_pass' => wp_generate_password(), 'role' => 'author', 'user_email' => 'lecteur@example.com',
]));
if (! get_page_by_path('note-privee-du-lecteur', OBJECT, 'post')) {
    wp_insert_post(['post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Note privée du lecteur', 'post_name' => 'note-privee-du-lecteur', 'post_author' => $reader->ID]);
}

// A child category with a few posts, for include_children
$parent = get_term_by('slug', 'e-commerce', 'category');
$child = get_term_by('slug', 'woocommerce-avance', 'category')
    ?: get_term((int) wp_insert_term('WooCommerce avancé', 'category', ['slug' => 'woocommerce-avance', 'parent' => $parent->term_id])['term_id'], 'category');
foreach ([$posts[12], $posts[15], $posts[33]] as $id) {
    wp_set_post_terms($id, [$child->term_id], 'category', true);
}

echo "editor {$editor->ID}, sticky ".implode(',', get_option('sticky_posts'))."\n";

// Metas of every kind for schema 4: several values per post, an empty value, a serialized array
$realisations = get_posts(['post_type' => 'realisation', 'posts_per_page' => 12, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'post_status' => 'publish']);
$materials = ['bois', 'acier', 'verre', 'béton'];
foreach ($realisations as $i => $id) {
    if (get_post_meta($id, 'materials', false) !== []) {
        continue;
    }
    if ($i === 0) {
        add_post_meta($id, 'materials', '');

        continue;
    }
    add_post_meta($id, 'materials', $materials[$i % 4]);
    if ($i % 2 === 0) {
        add_post_meta($id, 'materials', $materials[($i + 1) % 4]);
    }
}
foreach (array_slice($realisations, 0, 5) as $i => $id) {
    update_post_meta($id, 'gallery', [$i + 1, $i + 2]);
}

// Comments closed, pings closed on a few posts, for comment_status and ping_status
foreach ([$posts[2], $posts[6], $posts[11]] as $id) {
    if (get_post_field('comment_status', $id) !== 'closed') {
        wp_update_post(['ID' => $id, 'comment_status' => 'closed', 'ping_status' => 'closed']);
    }
}

// An empty value of a key with one value per post
$withoutEvent = get_posts(['post_type' => 'post', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [['key' => 'event_date', 'compare' => 'NOT EXISTS']], 'orderby' => 'ID', 'order' => 'ASC']);
if ($withoutEvent && ! get_posts(['post_type' => 'post', 'fields' => 'ids', 'meta_query' => [['key' => 'event_date', 'value' => '']]])) {
    add_post_meta($withoutEvent[0], 'event_date', '');
}

// Terms for the term query checks: an empty branch whose leaf has posts, an empty leaf, metas
$archives = get_term_by('slug', 'archives', 'category') ?: get_term((int) wp_insert_term('Archives', 'category', ['slug' => 'archives', 'description' => 'Anciennes rubriques'])['term_id'], 'category');
$year = get_term_by('slug', 'archives-2020', 'category') ?: get_term((int) wp_insert_term('Archives 2020', 'category', ['slug' => 'archives-2020', 'parent' => $archives->term_id])['term_id'], 'category');
$quarter = get_term_by('slug', 'archives-2020-t1', 'category') ?: get_term((int) wp_insert_term('Archives 2020, premier trimestre', 'category', ['slug' => 'archives-2020-t1', 'parent' => $year->term_id])['term_id'], 'category');
get_term_by('slug', 'rubrique-vide', 'category') ?: wp_insert_term('Rubrique vide', 'category', ['slug' => 'rubrique-vide']);
foreach ([$posts[50], $posts[51]] as $id) {
    wp_set_post_terms($id, [$quarter->term_id], 'category', true);
}
$colors = ['bleu', 'vert', 'rouge'];
foreach (get_terms(['taxonomy' => 'category', 'hide_empty' => false, 'orderby' => 'term_id']) as $i => $term) {
    if (get_term_meta($term->term_id, 'position', true) === '') {
        update_term_meta($term->term_id, 'position', ($i * 7) % 11);
        if ($i % 3 !== 2) {
            update_term_meta($term->term_id, 'color', $colors[$i % 3]);
        }
        if ($i % 4 === 0) {
            add_term_meta($term->term_id, 'aliases', 'alias-'.$i);
            add_term_meta($term->term_id, 'aliases', 'autre-'.$i);
        }
    }
}
// A tag named like a category
get_term_by('slug', 'wordpress-tag', 'post_tag') ?: wp_insert_term('WordPress', 'post_tag', ['slug' => 'wordpress-tag']);

// Media: images and documents, attached to published posts, to a draft, or to nothing
$draftParent = get_posts(['post_type' => 'post', 'post_status' => 'draft', 'posts_per_page' => 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC']);
$media = [
    ['photo-atelier', 'image/jpeg', $posts[4]], ['photo-equipe', 'image/jpeg', $posts[4]], ['schema-architecture', 'image/png', $posts[9]],
    ['logo-client', 'image/svg+xml', $posts[14]], ['plaquette-tarifs', 'application/pdf', $posts[9]], ['brouillon-visuel', 'image/jpeg', $draftParent[0] ?? 0],
    ['fond-ecran', 'image/png', 0], ['conditions-generales', 'application/pdf', 0],
];
foreach ($media as $i => [$slug, $mime, $parent]) {
    if (! get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'name' => $slug, 'fields' => 'ids'])) {
        // One hour apart: no tie on the date
        $date = gmdate('Y-m-d H:i:s', strtotime('2026-09-01 10:00:00') + $i * 3600);
        wp_insert_attachment(['post_title' => ucfirst(str_replace('-', ' ', $slug)), 'post_name' => $slug, 'post_mime_type' => $mime, 'post_status' => 'inherit', 'post_date' => $date, 'post_date_gmt' => $date], "2026/10/{$slug}", $parent);
    }
}

// Media in a custom taxonomy: WordPress reads their parent's status on its archive
$projectType = get_terms(['taxonomy' => 'project_type', 'number' => 1, 'hide_empty' => false, 'orderby' => 'term_id']);
foreach (['photo-atelier', 'brouillon-visuel', 'fond-ecran'] as $slug) {
    $attachment = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'name' => $slug, 'fields' => 'ids']);
    if ($attachment && $projectType) {
        wp_set_object_terms($attachment[0], [$projectType[0]->term_id], 'project_type', true);
    }
}
