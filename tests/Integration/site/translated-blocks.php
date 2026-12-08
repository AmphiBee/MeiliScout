<?php

/**
 * The listing block of a translated page is registered when the page is saved
 * with its language: save both pages again once they are linked.
 */

declare(strict_types=1);

foreach ([767, (int) pll_get_post(767, 'en')] as $id) {
    $page = get_post($id);
    wp_update_post(['ID' => $id, 'post_content' => wp_slash($page instanceof WP_Post ? $page->post_content : '')]);
}
