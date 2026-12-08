<?php

/**
 * What the listings filter on and the generator does not make: two more project
 * leads (the author facet) and the featured réalisations (the boolean facet).
 */

declare(strict_types=1);

$leads = [];
foreach (['lea-martin' => 'Léa Martin', 'hugo-bernard' => 'Hugo Bernard'] as $login => $name) {
    $leads[] = (int) wp_insert_user([
        'user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => 'author',
        'display_name' => $name, 'user_email' => $login.'@example.com',
    ]);
}

$realisations = get_posts(['post_type' => 'realisation', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids']);
foreach ($realisations as $i => $id) {
    if ($i % 3 !== 0) {
        wp_update_post(['ID' => $id, 'post_author' => $leads[$i % 3 - 1]]);
    }
    if ($i % 4 === 0) {
        update_post_meta($id, 'featured', '1');
    }
}
