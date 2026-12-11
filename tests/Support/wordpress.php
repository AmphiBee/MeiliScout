<?php

declare(strict_types=1);

/*
 * The one set of WordPress stand-ins of the unit suite. A test never declares a
 * function: it says what one answers, and reads what it was asked.
 *
 *     wpStub('get_locale', 'fr_FR');
 *     wpStub('get_term_link', fn ($term) => "https://example.test/{$term}");
 *     expect(wpCalls('wp_enqueue_script'))->toHaveCount(1);
 */

function wpStub(string $function, mixed $answer): void
{
    $GLOBALS['wp_stubs'][$function] = $answer;
}

/** @return list<array<int, mixed>> the arguments of each call */
function wpCalls(string $function): array
{
    return $GLOBALS['wp_calls'][$function] ?? [];
}

/** @param array<int, mixed> $args */
function wpAnswer(string $function, array $args, mixed $default = null): mixed
{
    $GLOBALS['wp_calls'][$function][] = $args;

    if (! array_key_exists($function, $GLOBALS['wp_stubs'] ?? [])) {
        return $default;
    }

    $answer = $GLOBALS['wp_stubs'][$function];

    return $answer instanceof Closure ? $answer(...$args) : $answer;
}

if (! function_exists('__')) {
    function __($text, $domain = 'default')
    {
        $GLOBALS['wp_calls']['__'][] = func_get_args();

        if (array_key_exists('__', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['__'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $text;
    }
}

if (! function_exists('_n')) {
    function _n($single, $plural, $number, $domain = 'default')
    {
        $GLOBALS['wp_calls']['_n'][] = func_get_args();

        if (array_key_exists('_n', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['_n'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $number === 1 ? $single : $plural;
    }
}

if (! function_exists('_prime_post_caches')) {
    function _prime_post_caches($ids, $terms = true, $meta = true)
    {
        $GLOBALS['wp_calls']['_prime_post_caches'][] = func_get_args();

        if (array_key_exists('_prime_post_caches', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['_prime_post_caches'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $GLOBALS['primed'] = $ids;
    }
}

if (! function_exists('apply_filters_ref_array')) {
    function apply_filters_ref_array($hook, $args)
    {
        $GLOBALS['wp_calls']['apply_filters_ref_array'][] = func_get_args();

        if (array_key_exists('apply_filters_ref_array', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['apply_filters_ref_array'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['filters'][$hook] ?? $args[0];
    }
}

if (! function_exists('current_filter')) {
    function current_filter()
    {
        $GLOBALS['wp_calls']['current_filter'][] = func_get_args();

        if (array_key_exists('current_filter', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['current_filter'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['current_filter'] ?? '';
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can($capability, ...$args)
    {
        $GLOBALS['wp_calls']['current_user_can'][] = func_get_args();

        if (array_key_exists('current_user_can', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['current_user_can'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return in_array($capability, $GLOBALS['capabilities'] ?? [], true);
    }
}

if (! function_exists('esc_url_raw')) {
    function esc_url_raw($url)
    {
        $GLOBALS['wp_calls']['esc_url_raw'][] = func_get_args();

        if (array_key_exists('esc_url_raw', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['esc_url_raw'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return (string) $url;
    }
}

if (! function_exists('get_ancestors')) {
    function get_ancestors($id, $type = '', $resourceType = '')
    {
        $GLOBALS['wp_calls']['get_ancestors'][] = func_get_args();

        if (array_key_exists('get_ancestors', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_ancestors'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['ancestors'][$id] ?? [];
    }
}

if (! function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        $GLOBALS['wp_calls']['get_current_user_id'][] = func_get_args();

        if (array_key_exists('get_current_user_id', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_current_user_id'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['current_user_id'] ?? 0;
    }
}

if (! function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($type)
    {
        $GLOBALS['wp_calls']['get_object_taxonomies'][] = func_get_args();

        if (array_key_exists('get_object_taxonomies', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_object_taxonomies'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return [];
    }
}

if (! function_exists('get_permalink')) {
    function get_permalink($post)
    {
        $GLOBALS['wp_calls']['get_permalink'][] = func_get_args();

        if (array_key_exists('get_permalink', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_permalink'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return 'https://example.test/?p='.$post->ID;
    }
}

if (! function_exists('get_post')) {
    function get_post($post)
    {
        $GLOBALS['wp_calls']['get_post'][] = func_get_args();

        if (array_key_exists('get_post', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_post'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['posts'][$post] ?? null;
    }
}

if (! function_exists('get_post_meta')) {
    function get_post_meta($id, $key, $single = false)
    {
        $GLOBALS['wp_calls']['get_post_meta'][] = func_get_args();

        if (array_key_exists('get_post_meta', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_post_meta'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $values = (array) ($GLOBALS['meta'][$key] ?? []);

        return $single ? ($values[0] ?? '') : $values;
    }
}

if (! function_exists('get_post_stati')) {
    function get_post_stati($args = [], $output = 'names')
    {
        $GLOBALS['wp_calls']['get_post_stati'][] = func_get_args();

        if (array_key_exists('get_post_stati', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_post_stati'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return match (true) {
            ! empty($args['public']) => ['publish' => 'publish'],
            ! empty($args['private']) => ['private' => 'private'],
            ! empty($args['protected']) => ['draft' => 'draft', 'pending' => 'pending', 'future' => 'future'],
            ! empty($args['exclude_from_search']) => ['trash' => 'trash', 'auto-draft' => 'auto-draft'],
            default => ['publish' => 'publish', 'private' => 'private', 'draft' => 'draft', 'trash' => 'trash', 'auto-draft' => 'auto-draft'],
        };
    }
}

if (! function_exists('get_post_thumbnail_id')) {
    function get_post_thumbnail_id($post)
    {
        $GLOBALS['wp_calls']['get_post_thumbnail_id'][] = func_get_args();

        if (array_key_exists('get_post_thumbnail_id', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_post_thumbnail_id'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return (int) (($GLOBALS['meta']['_thumbnail_id'] ?? [0])[0] ?? 0);
    }
}

if (! function_exists('get_post_type_object')) {
    function get_post_type_object($type)
    {
        $GLOBALS['wp_calls']['get_post_type_object'][] = func_get_args();

        if (array_key_exists('get_post_type_object', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_post_type_object'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return (object) ['cap' => (object) ['read_private_posts' => "read_private_{$type}s"], 'hierarchical' => $type === 'page'];
    }
}

if (! function_exists('get_post_types')) {
    function get_post_types($args = [], $output = 'names')
    {
        $GLOBALS['wp_calls']['get_post_types'][] = func_get_args();

        if (array_key_exists('get_post_types', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_post_types'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return ['post' => 'post', 'page' => 'page'];
    }
}

if (! function_exists('get_posts')) {
    function get_posts($args)
    {
        $GLOBALS['wp_calls']['get_posts'][] = func_get_args();

        if (array_key_exists('get_posts', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_posts'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $GLOBALS['get_posts_args'][] = $args;

        // A site's posts, by id, of the types asked for, as get_posts() pages them
        $posts = array_values(array_filter($GLOBALS['site_posts'] ?? [], fn ($post) => in_array($post->post_type, (array) $args['post_type'], true)));

        return array_slice($posts, $args['offset'] ?? 0, $args['posts_per_page']);
    }
}

if (! function_exists('get_taxonomies')) {
    function get_taxonomies($args = [], $output = 'names')
    {
        $GLOBALS['wp_calls']['get_taxonomies'][] = func_get_args();

        if (array_key_exists('get_taxonomies', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_taxonomies'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return ['category' => 'category'];
    }
}

if (! function_exists('get_taxonomy')) {
    function get_taxonomy($taxonomy)
    {
        $GLOBALS['wp_calls']['get_taxonomy'][] = func_get_args();

        if (array_key_exists('get_taxonomy', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_taxonomy'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        if (! taxonomy_exists($taxonomy)) {
            return false;
        }

        return (object) [
            'name' => $taxonomy,
            'hierarchical' => $taxonomy === 'category',
            'labels' => (object) ['singular_name' => $taxonomy === 'category' ? 'Category' : 'Tag'],
        ];
    }
}

if (! function_exists('get_term')) {
    function get_term($id, $taxonomy = '')
    {
        $GLOBALS['wp_calls']['get_term'][] = func_get_args();

        if (array_key_exists('get_term', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_term'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['terms'][$id] ?? null;
    }
}

if (! function_exists('get_term_by')) {
    function get_term_by($field, $value, $taxonomy = '')
    {
        $GLOBALS['wp_calls']['get_term_by'][] = func_get_args();

        if (array_key_exists('get_term_by', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_term_by'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        foreach ($GLOBALS['tax_terms'] ?? [] as $term) {
            if ($term->taxonomy === $taxonomy && (string) $term->{$field} === (string) $value) {
                return $term;
            }
        }

        return false;
    }
}

if (! function_exists('get_term_children')) {
    function get_term_children($termId, $taxonomy)
    {
        $GLOBALS['wp_calls']['get_term_children'][] = func_get_args();

        if (array_key_exists('get_term_children', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_term_children'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['term_children'][$termId] ?? [];
    }
}

if (! function_exists('get_terms')) {
    function get_terms($args)
    {
        $GLOBALS['wp_calls']['get_terms'][] = func_get_args();

        if (array_key_exists('get_terms', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_terms'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $GLOBALS['terms_asked'][] = $args;

        foreach ((array) $args['taxonomy'] as $taxonomy) {
            if (! taxonomy_exists($taxonomy)) {
                return new WP_Error('invalid_taxonomy', 'Invalid taxonomy.');
            }
        }

        return array_map(fn ($taxonomy) => (object) ['term_id' => 1, 'taxonomy' => $taxonomy], (array) $args['taxonomy']);
    }
}

if (! function_exists('get_transient')) {
    function get_transient($key)
    {
        $GLOBALS['wp_calls']['get_transient'][] = func_get_args();

        if (array_key_exists('get_transient', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_transient'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['transients'][$key] ?? false;
    }
}

if (! function_exists('get_user_by')) {
    function get_user_by($field, $value)
    {
        $GLOBALS['wp_calls']['get_user_by'][] = func_get_args();

        if (array_key_exists('get_user_by', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['get_user_by'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['users'][$field][$value] ?? false;
    }
}

if (! function_exists('has_filter')) {
    function has_filter($hook, $callback = false)
    {
        $GLOBALS['wp_calls']['has_filter'][] = func_get_args();

        // As apply_filters(): a hook is filtered when a test set its value
        return array_key_exists($hook, $GLOBALS['filters'] ?? []);
    }
}

if (! function_exists('is_admin')) {
    function is_admin()
    {
        $GLOBALS['wp_calls']['is_admin'][] = func_get_args();

        if (array_key_exists('is_admin', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['is_admin'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return ! empty($GLOBALS['is_admin']);
    }
}

if (! function_exists('is_taxonomy_hierarchical')) {
    function is_taxonomy_hierarchical($taxonomy)
    {
        $GLOBALS['wp_calls']['is_taxonomy_hierarchical'][] = func_get_args();

        if (array_key_exists('is_taxonomy_hierarchical', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['is_taxonomy_hierarchical'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return in_array($taxonomy, $GLOBALS['hierarchical'] ?? [], true);
    }
}

if (! function_exists('is_user_logged_in')) {
    function is_user_logged_in()
    {
        $GLOBALS['wp_calls']['is_user_logged_in'][] = func_get_args();

        if (array_key_exists('is_user_logged_in', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['is_user_logged_in'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return ! empty($GLOBALS['logged_in']);
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        $GLOBALS['wp_calls']['is_wp_error'][] = func_get_args();

        if (array_key_exists('is_wp_error', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['is_wp_error'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $thing instanceof WP_Error;
    }
}

if (! function_exists('maybe_unserialize')) {
    function maybe_unserialize($value)
    {
        $GLOBALS['wp_calls']['maybe_unserialize'][] = func_get_args();

        if (array_key_exists('maybe_unserialize', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['maybe_unserialize'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $value;
    }
}

if (! function_exists('post_type_exists')) {
    function post_type_exists($type)
    {
        $GLOBALS['wp_calls']['post_type_exists'][] = func_get_args();

        if (array_key_exists('post_type_exists', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['post_type_exists'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return in_array($type, $GLOBALS['portability_post_types'] ?? [$type], true);
    }
}

if (! function_exists('sanitize_hex_color')) {
    function sanitize_hex_color($color)
    {
        $GLOBALS['wp_calls']['sanitize_hex_color'][] = func_get_args();

        if (array_key_exists('sanitize_hex_color', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['sanitize_hex_color'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', (string) $color) ? $color : null;
    }
}

if (! function_exists('sanitize_key')) {
    function sanitize_key($key)
    {
        $GLOBALS['wp_calls']['sanitize_key'][] = func_get_args();

        if (array_key_exists('sanitize_key', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['sanitize_key'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}

if (! function_exists('sanitize_title_for_query')) {
    function sanitize_title_for_query($title)
    {
        $GLOBALS['wp_calls']['sanitize_title_for_query'][] = func_get_args();

        if (array_key_exists('sanitize_title_for_query', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['sanitize_title_for_query'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return strtolower((string) $title);
    }
}

if (! function_exists('set_transient')) {
    function set_transient($key, $value, $ttl = 0)
    {
        $GLOBALS['wp_calls']['set_transient'][] = func_get_args();

        if (array_key_exists('set_transient', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['set_transient'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $GLOBALS['transients'][$key] = $value;

        return true;
    }
}

if (! function_exists('taxonomy_exists')) {
    function taxonomy_exists($taxonomy)
    {
        $GLOBALS['wp_calls']['taxonomy_exists'][] = func_get_args();

        if (array_key_exists('taxonomy_exists', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['taxonomy_exists'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return empty($GLOBALS['listings_wordpress']) || in_array($taxonomy, ['category', 'post_tag'], true);
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit($value)
    {
        $GLOBALS['wp_calls']['trailingslashit'][] = func_get_args();

        if (array_key_exists('trailingslashit', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['trailingslashit'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return rtrim((string) $value, '/\\').'/';
    }
}

if (! function_exists('untrailingslashit')) {
    function untrailingslashit($value)
    {
        $GLOBALS['wp_calls']['untrailingslashit'][] = func_get_args();

        if (array_key_exists('untrailingslashit', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['untrailingslashit'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return rtrim((string) $value, '/\\');
    }
}

if (! function_exists('user_trailingslashit')) {
    function user_trailingslashit($url, $type = '')
    {
        $GLOBALS['wp_calls']['user_trailingslashit'][] = func_get_args();

        if (array_key_exists('user_trailingslashit', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['user_trailingslashit'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return trailingslashit($url);
    }
}

if (! function_exists('wp_cache_add_non_persistent_groups')) {
    function wp_cache_add_non_persistent_groups($groups)
    {
        $GLOBALS['wp_calls']['wp_cache_add_non_persistent_groups'][] = func_get_args();

        if (array_key_exists('wp_cache_add_non_persistent_groups', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_cache_add_non_persistent_groups'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        global $wp_object_cache;
        $wp_object_cache->ignored_groups = array_unique(array_merge($wp_object_cache->ignored_groups, (array) $groups));
    }
}

if (! function_exists('wp_cache_flush_runtime')) {
    function wp_cache_flush_runtime()
    {
        $GLOBALS['wp_calls']['wp_cache_flush_runtime'][] = func_get_args();

        if (array_key_exists('wp_cache_flush_runtime', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_cache_flush_runtime'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $GLOBALS['runtime_flushes'] = ($GLOBALS['runtime_flushes'] ?? 0) + 1;

        return true;
    }
}

if (! function_exists('wp_count_posts')) {
    function wp_count_posts($type = 'post', $perm = '')
    {
        $GLOBALS['wp_calls']['wp_count_posts'][] = func_get_args();

        if (array_key_exists('wp_count_posts', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_count_posts'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return (object) ($GLOBALS['post_counts'][$type] ?? ['publish' => 5]);
    }
}

if (! function_exists('wp_doing_ajax')) {
    function wp_doing_ajax()
    {
        $GLOBALS['wp_calls']['wp_doing_ajax'][] = func_get_args();

        if (array_key_exists('wp_doing_ajax', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_doing_ajax'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return ! empty($GLOBALS['doing_ajax']);
    }
}

if (! function_exists('wp_get_attachment_image_src')) {
    function wp_get_attachment_image_src($id, $size)
    {
        $GLOBALS['wp_calls']['wp_get_attachment_image_src'][] = func_get_args();

        if (array_key_exists('wp_get_attachment_image_src', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_get_attachment_image_src'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['images'][$id] ?? false;
    }
}

if (! function_exists('wp_get_post_terms')) {
    function wp_get_post_terms($id, $taxonomy)
    {
        $GLOBALS['wp_calls']['wp_get_post_terms'][] = func_get_args();

        if (array_key_exists('wp_get_post_terms', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_get_post_terms'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return [];
    }
}

if (! function_exists('wp_is_post_revision')) {
    function wp_is_post_revision($post)
    {
        $GLOBALS['wp_calls']['wp_is_post_revision'][] = func_get_args();

        if (array_key_exists('wp_is_post_revision', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_is_post_revision'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['revisions'][$post] ?? false;
    }
}

if (! function_exists('wp_json_encode')) {
    function wp_json_encode($value, $flags = 0)
    {
        $GLOBALS['wp_calls']['wp_json_encode'][] = func_get_args();

        if (array_key_exists('wp_json_encode', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_json_encode'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return json_encode($value, $flags);
    }
}

if (! function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = [])
    {
        $GLOBALS['wp_calls']['wp_next_scheduled'][] = func_get_args();

        if (array_key_exists('wp_next_scheduled', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_next_scheduled'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        foreach ($GLOBALS['cron'] ?? [] as $event) {
            if ($event['hook'] === $hook && $event['args'] === $args) {
                return $event['timestamp'];
            }
        }

        return false;
    }
}

if (! function_exists('wp_parse_id_list')) {
    function wp_parse_id_list($list)
    {
        $GLOBALS['wp_calls']['wp_parse_id_list'][] = func_get_args();

        if (array_key_exists('wp_parse_id_list', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_parse_id_list'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return array_unique(array_map(fn ($id) => abs((int) $id), (array) $list));
    }
}

if (! function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = [])
    {
        $GLOBALS['wp_calls']['wp_remote_get'][] = func_get_args();

        if (array_key_exists('wp_remote_get', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_remote_get'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $GLOBALS['probe_response'];
    }
}

if (! function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response)
    {
        $GLOBALS['wp_calls']['wp_remote_retrieve_body'][] = func_get_args();

        if (array_key_exists('wp_remote_retrieve_body', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_remote_retrieve_body'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $response['body'];
    }
}

if (! function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, $header)
    {
        $GLOBALS['wp_calls']['wp_remote_retrieve_header'][] = func_get_args();

        if (array_key_exists('wp_remote_retrieve_header', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_remote_retrieve_header'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $response['headers'][$header] ?? '';
    }
}

if (! function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response)
    {
        $GLOBALS['wp_calls']['wp_remote_retrieve_response_code'][] = func_get_args();

        if (array_key_exists('wp_remote_retrieve_response_code', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_remote_retrieve_response_code'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return $response['response']['code'];
    }
}

if (! function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = [])
    {
        $GLOBALS['wp_calls']['wp_schedule_single_event'][] = func_get_args();

        if (array_key_exists('wp_schedule_single_event', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_schedule_single_event'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        $GLOBALS['cron'][] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args];

        return true;
    }
}

if (! function_exists('wp_timezone')) {
    function wp_timezone(): DateTimeZone
    {
        $GLOBALS['wp_calls']['wp_timezone'][] = func_get_args();

        if (array_key_exists('wp_timezone', $GLOBALS['wp_stubs'] ?? [])) {
            $answer = $GLOBALS['wp_stubs']['wp_timezone'];

            return $answer instanceof Closure ? $answer(...func_get_args()) : $answer;
        }

        return new DateTimeZone('UTC');
    }
}

if (! function_exists('_doing_it_wrong')) {
    function _doing_it_wrong(...$args)
    {
        return wpAnswer('_doing_it_wrong', $args);
    }
}

if (! function_exists('_get_cron_array')) {
    function _get_cron_array(...$args)
    {
        return wpAnswer('_get_cron_array', $args);
    }
}

if (! function_exists('_get_term_children')) {
    function _get_term_children(...$args)
    {
        return wpAnswer('_get_term_children', $args);
    }
}

if (! function_exists('_get_term_hierarchy')) {
    function _get_term_hierarchy(...$args)
    {
        return wpAnswer('_get_term_hierarchy', $args);
    }
}

if (! function_exists('_pad_term_counts')) {
    function _pad_term_counts(...$args)
    {
        return wpAnswer('_pad_term_counts', $args);
    }
}

if (! function_exists('_prime_term_caches')) {
    function _prime_term_caches(...$args)
    {
        return wpAnswer('_prime_term_caches', $args);
    }
}

if (! function_exists('add_filter')) {
    function add_filter(...$args)
    {
        return wpAnswer('add_filter', $args);
    }
}

if (! function_exists('add_menu_page')) {
    function add_menu_page(...$args)
    {
        return wpAnswer('add_menu_page', $args);
    }
}

if (! function_exists('add_query_arg')) {
    function add_query_arg(...$args)
    {
        return wpAnswer('add_query_arg', $args);
    }
}

if (! function_exists('admin_url')) {
    function admin_url(...$args)
    {
        return wpAnswer('admin_url', $args);
    }
}

if (! function_exists('bloginfo')) {
    function bloginfo(...$args)
    {
        return wpAnswer('bloginfo', $args);
    }
}

if (! function_exists('body_class')) {
    function body_class(...$args)
    {
        return wpAnswer('body_class', $args);
    }
}

if (! function_exists('dbDelta')) {
    function dbDelta(...$args)
    {
        return wpAnswer('dbDelta', $args);
    }
}

if (! function_exists('delete_transient')) {
    function delete_transient(...$args)
    {
        return wpAnswer('delete_transient', $args);
    }
}

if (! function_exists('did_action')) {
    function did_action(...$args)
    {
        return wpAnswer('did_action', $args);
    }
}

if (! function_exists('do_action')) {
    function do_action(...$args)
    {
        return wpAnswer('do_action', $args);
    }
}

if (! function_exists('esc_attr')) {
    function esc_attr(...$args)
    {
        return wpAnswer('esc_attr', $args, htmlspecialchars((string) $args[0], ENT_QUOTES));
    }
}

if (! function_exists('esc_attr__')) {
    function esc_attr__(...$args)
    {
        return wpAnswer('esc_attr__', $args, htmlspecialchars((string) $args[0], ENT_QUOTES));
    }
}

if (! function_exists('esc_html')) {
    function esc_html(...$args)
    {
        return wpAnswer('esc_html', $args, htmlspecialchars((string) $args[0], ENT_QUOTES));
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__(...$args)
    {
        return wpAnswer('esc_html__', $args, htmlspecialchars((string) $args[0], ENT_QUOTES));
    }
}

if (! function_exists('esc_html_e')) {
    function esc_html_e(...$args)
    {
        return wpAnswer('esc_html_e', $args);
    }
}

if (! function_exists('esc_textarea')) {
    function esc_textarea(...$args)
    {
        return wpAnswer('esc_textarea', $args, htmlspecialchars((string) $args[0], ENT_QUOTES));
    }
}

if (! function_exists('esc_url')) {
    function esc_url(...$args)
    {
        return wpAnswer('esc_url', $args, (string) $args[0]);
    }
}

if (! function_exists('esc_xml')) {
    function esc_xml(...$args)
    {
        return wpAnswer('esc_xml', $args, htmlspecialchars((string) $args[0], ENT_QUOTES | ENT_XML1));
    }
}

if (! function_exists('get_available_languages')) {
    function get_available_languages(...$args)
    {
        return wpAnswer('get_available_languages', $args);
    }
}

if (! function_exists('get_block_wrapper_attributes')) {
    function get_block_wrapper_attributes(...$args)
    {
        return wpAnswer('get_block_wrapper_attributes', $args);
    }
}

if (! function_exists('get_bloginfo')) {
    function get_bloginfo(...$args)
    {
        return wpAnswer('get_bloginfo', $args);
    }
}

if (! function_exists('get_children')) {
    function get_children(...$args)
    {
        return wpAnswer('get_children', $args);
    }
}

if (! function_exists('get_current_blog_id')) {
    function get_current_blog_id(...$args)
    {
        return wpAnswer('get_current_blog_id', $args);
    }
}

if (! function_exists('get_edit_post_link')) {
    function get_edit_post_link(...$args)
    {
        return wpAnswer('get_edit_post_link', $args);
    }
}

if (! function_exists('get_locale')) {
    function get_locale(...$args)
    {
        return wpAnswer('get_locale', $args);
    }
}

if (! function_exists('get_page_uri')) {
    function get_page_uri(...$args)
    {
        return wpAnswer('get_page_uri', $args);
    }
}

if (! function_exists('get_post_ancestors')) {
    function get_post_ancestors(...$args)
    {
        return wpAnswer('get_post_ancestors', $args);
    }
}

if (! function_exists('get_post_field')) {
    function get_post_field(...$args)
    {
        return wpAnswer('get_post_field', $args);
    }
}

if (! function_exists('get_post_status')) {
    function get_post_status(...$args)
    {
        return wpAnswer('get_post_status', $args);
    }
}

if (! function_exists('get_post_type')) {
    function get_post_type(...$args)
    {
        return wpAnswer('get_post_type', $args);
    }
}

if (! function_exists('get_post_type_archive_link')) {
    function get_post_type_archive_link(...$args)
    {
        return wpAnswer('get_post_type_archive_link', $args);
    }
}

if (! function_exists('get_queried_object_id')) {
    function get_queried_object_id(...$args)
    {
        return wpAnswer('get_queried_object_id', $args);
    }
}

if (! function_exists('get_query_var')) {
    function get_query_var(...$args)
    {
        return wpAnswer('get_query_var', $args);
    }
}

if (! function_exists('get_search_query')) {
    function get_search_query(...$args)
    {
        return wpAnswer('get_search_query', $args);
    }
}

if (! function_exists('get_taxonomies_for_attachments')) {
    function get_taxonomies_for_attachments(...$args)
    {
        return wpAnswer('get_taxonomies_for_attachments', $args);
    }
}

if (! function_exists('get_term_link')) {
    function get_term_link(...$args)
    {
        return wpAnswer('get_term_link', $args);
    }
}

if (! function_exists('get_term_meta')) {
    function get_term_meta(...$args)
    {
        return wpAnswer('get_term_meta', $args);
    }
}

if (! function_exists('get_the_date')) {
    function get_the_date(...$args)
    {
        return wpAnswer('get_the_date', $args);
    }
}

if (! function_exists('get_the_excerpt')) {
    function get_the_excerpt(...$args)
    {
        return wpAnswer('get_the_excerpt', $args);
    }
}

if (! function_exists('get_the_title')) {
    function get_the_title(...$args)
    {
        return wpAnswer('get_the_title', $args);
    }
}

if (! function_exists('get_users')) {
    function get_users(...$args)
    {
        return wpAnswer('get_users', $args);
    }
}

if (! function_exists('has_action')) {
    function has_action(...$args)
    {
        return wpAnswer('has_action', $args);
    }
}

if (! function_exists('has_block')) {
    function has_block(...$args)
    {
        return wpAnswer('has_block', $args);
    }
}

if (! function_exists('is_404')) {
    function is_404(...$args)
    {
        return wpAnswer('is_404', $args);
    }
}

if (! function_exists('is_feed')) {
    function is_feed(...$args)
    {
        return wpAnswer('is_feed', $args);
    }
}

if (! function_exists('is_front_page')) {
    function is_front_page(...$args)
    {
        return wpAnswer('is_front_page', $args);
    }
}

if (! function_exists('is_object_in_taxonomy')) {
    function is_object_in_taxonomy(...$args)
    {
        return wpAnswer('is_object_in_taxonomy', $args);
    }
}

if (! function_exists('is_post_type_archive')) {
    function is_post_type_archive(...$args)
    {
        return wpAnswer('is_post_type_archive', $args);
    }
}

if (! function_exists('is_serialized')) {
    function is_serialized(...$args)
    {
        return wpAnswer('is_serialized', $args);
    }
}

if (! function_exists('is_singular')) {
    function is_singular(...$args)
    {
        return wpAnswer('is_singular', $args);
    }
}

if (! function_exists('is_ssl')) {
    function is_ssl(...$args)
    {
        return wpAnswer('is_ssl', $args);
    }
}

if (! function_exists('language_attributes')) {
    function language_attributes(...$args)
    {
        return wpAnswer('language_attributes', $args);
    }
}

if (! function_exists('load_plugin_textdomain')) {
    function load_plugin_textdomain(...$args)
    {
        return wpAnswer('load_plugin_textdomain', $args);
    }
}

if (! function_exists('load_template')) {
    function load_template(...$args)
    {
        return wpAnswer('load_template', $args);
    }
}

if (! function_exists('locate_template')) {
    function locate_template(...$args)
    {
        return wpAnswer('locate_template', $args);
    }
}

if (! function_exists('nocache_headers')) {
    function nocache_headers(...$args)
    {
        return wpAnswer('nocache_headers', $args);
    }
}

if (! function_exists('number_format_i18n')) {
    function number_format_i18n(...$args)
    {
        return wpAnswer('number_format_i18n', $args, number_format((float) $args[0], $args[1] ?? 0));
    }
}

if (! function_exists('parse_blocks')) {
    function parse_blocks(...$args)
    {
        return wpAnswer('parse_blocks', $args);
    }
}

if (! function_exists('plugin_basename')) {
    function plugin_basename(...$args)
    {
        return wpAnswer('plugin_basename', $args);
    }
}

if (! function_exists('plugins_url')) {
    function plugins_url(...$args)
    {
        return wpAnswer('plugins_url', $args);
    }
}

if (! function_exists('register_block_type')) {
    function register_block_type(...$args)
    {
        return wpAnswer('register_block_type', $args);
    }
}

if (! function_exists('register_rest_route')) {
    function register_rest_route(...$args)
    {
        return wpAnswer('register_rest_route', $args);
    }
}

if (! function_exists('remove_action')) {
    function remove_action(...$args)
    {
        return wpAnswer('remove_action', $args);
    }
}

if (! function_exists('remove_filter')) {
    function remove_filter(...$args)
    {
        return wpAnswer('remove_filter', $args);
    }
}

if (! function_exists('render_block')) {
    function render_block(...$args)
    {
        return wpAnswer('render_block', $args);
    }
}

if (! function_exists('rest_ensure_response')) {
    function rest_ensure_response(...$args)
    {
        return wpAnswer('rest_ensure_response', $args, $args[0] instanceof WP_REST_Response || $args[0] instanceof WP_Error ? $args[0] : new WP_REST_Response($args[0]));
    }
}

if (! function_exists('rest_url')) {
    function rest_url(...$args)
    {
        return wpAnswer('rest_url', $args);
    }
}

if (! function_exists('restore_previous_locale')) {
    function restore_previous_locale(...$args)
    {
        return wpAnswer('restore_previous_locale', $args);
    }
}

if (! function_exists('sanitize_file_name')) {
    function sanitize_file_name(...$args)
    {
        return wpAnswer('sanitize_file_name', $args);
    }
}

if (! function_exists('sanitize_term_field')) {
    function sanitize_term_field(...$args)
    {
        return wpAnswer('sanitize_term_field', $args);
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(...$args)
    {
        return wpAnswer('sanitize_text_field', $args, trim(strip_tags((string) $args[0])));
    }
}

if (! function_exists('selected')) {
    function selected(...$args)
    {
        return wpAnswer('selected', $args);
    }
}

if (! function_exists('spawn_cron')) {
    function spawn_cron(...$args)
    {
        return wpAnswer('spawn_cron', $args);
    }
}

if (! function_exists('status_header')) {
    function status_header(...$args)
    {
        return wpAnswer('status_header', $args);
    }
}

if (! function_exists('switch_to_locale')) {
    function switch_to_locale(...$args)
    {
        return wpAnswer('switch_to_locale', $args);
    }
}

if (! function_exists('update_meta_cache')) {
    function update_meta_cache(...$args)
    {
        return wpAnswer('update_meta_cache', $args);
    }
}

if (! function_exists('update_object_term_cache')) {
    function update_object_term_cache(...$args)
    {
        return wpAnswer('update_object_term_cache', $args);
    }
}

if (! function_exists('update_termmeta_cache')) {
    function update_termmeta_cache(...$args)
    {
        return wpAnswer('update_termmeta_cache', $args);
    }
}

if (! function_exists('wp_add_inline_script')) {
    function wp_add_inline_script(...$args)
    {
        return wpAnswer('wp_add_inline_script', $args);
    }
}

if (! function_exists('wp_add_inline_style')) {
    function wp_add_inline_style(...$args)
    {
        return wpAnswer('wp_add_inline_style', $args);
    }
}

if (! function_exists('wp_body_open')) {
    function wp_body_open(...$args)
    {
        return wpAnswer('wp_body_open', $args);
    }
}

if (! function_exists('wp_cache_get')) {
    function wp_cache_get(...$args)
    {
        return wpAnswer('wp_cache_get', $args);
    }
}

if (! function_exists('wp_count_terms')) {
    function wp_count_terms(...$args)
    {
        return wpAnswer('wp_count_terms', $args);
    }
}

if (! function_exists('wp_create_nonce')) {
    function wp_create_nonce(...$args)
    {
        return wpAnswer('wp_create_nonce', $args);
    }
}

if (! function_exists('wp_die')) {
    function wp_die(...$args)
    {
        return wpAnswer('wp_die', $args);
    }
}

if (! function_exists('wp_enqueue_script')) {
    function wp_enqueue_script(...$args)
    {
        return wpAnswer('wp_enqueue_script', $args);
    }
}

if (! function_exists('wp_enqueue_script_module')) {
    function wp_enqueue_script_module(...$args)
    {
        return wpAnswer('wp_enqueue_script_module', $args);
    }
}

if (! function_exists('wp_enqueue_style')) {
    function wp_enqueue_style(...$args)
    {
        return wpAnswer('wp_enqueue_style', $args);
    }
}

if (! function_exists('wp_footer')) {
    function wp_footer(...$args)
    {
        return wpAnswer('wp_footer', $args);
    }
}

if (! function_exists('wp_generate_password')) {
    function wp_generate_password(...$args)
    {
        return wpAnswer('wp_generate_password', $args);
    }
}

if (! function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(...$args)
    {
        return wpAnswer('wp_generate_uuid4', $args);
    }
}

if (! function_exists('wp_get_referer')) {
    function wp_get_referer(...$args)
    {
        return wpAnswer('wp_get_referer', $args);
    }
}

if (! function_exists('wp_head')) {
    function wp_head(...$args)
    {
        return wpAnswer('wp_head', $args);
    }
}

if (! function_exists('wp_interactivity_data_wp_context')) {
    function wp_interactivity_data_wp_context(...$args)
    {
        return wpAnswer('wp_interactivity_data_wp_context', $args);
    }
}

if (! function_exists('wp_interactivity_get_context')) {
    function wp_interactivity_get_context(...$args)
    {
        return wpAnswer('wp_interactivity_get_context', $args);
    }
}

if (! function_exists('wp_interactivity_process_directives')) {
    function wp_interactivity_process_directives(...$args)
    {
        return wpAnswer('wp_interactivity_process_directives', $args);
    }
}

if (! function_exists('wp_interactivity_state')) {
    function wp_interactivity_state(...$args)
    {
        return wpAnswer('wp_interactivity_state', $args);
    }
}

if (! function_exists('wp_is_post_autosave')) {
    function wp_is_post_autosave(...$args)
    {
        return wpAnswer('wp_is_post_autosave', $args);
    }
}

if (! function_exists('wp_kses_post')) {
    function wp_kses_post(...$args)
    {
        return wpAnswer('wp_kses_post', $args, (string) $args[0]);
    }
}

if (! function_exists('wp_lazyload_term_meta')) {
    function wp_lazyload_term_meta(...$args)
    {
        return wpAnswer('wp_lazyload_term_meta', $args);
    }
}

if (! function_exists('wp_mkdir_p')) {
    function wp_mkdir_p(...$args)
    {
        return wpAnswer('wp_mkdir_p', $args);
    }
}

if (! function_exists('wp_nonce_field')) {
    function wp_nonce_field(...$args)
    {
        return wpAnswer('wp_nonce_field', $args);
    }
}

if (! function_exists('wp_parse_url')) {
    function wp_parse_url(...$args)
    {
        return wpAnswer('wp_parse_url', $args, parse_url((string) $args[0], $args[1] ?? -1));
    }
}

if (! function_exists('wp_register_script')) {
    function wp_register_script(...$args)
    {
        return wpAnswer('wp_register_script', $args);
    }
}

if (! function_exists('wp_register_script_module')) {
    function wp_register_script_module(...$args)
    {
        return wpAnswer('wp_register_script_module', $args);
    }
}

if (! function_exists('wp_register_style')) {
    function wp_register_style(...$args)
    {
        return wpAnswer('wp_register_style', $args);
    }
}

if (! function_exists('wp_remote_request')) {
    function wp_remote_request(...$args)
    {
        return wpAnswer('wp_remote_request', $args);
    }
}

if (! function_exists('wp_reset_postdata')) {
    function wp_reset_postdata(...$args)
    {
        return wpAnswer('wp_reset_postdata', $args);
    }
}

if (! function_exists('wp_safe_redirect')) {
    function wp_safe_redirect(...$args)
    {
        return wpAnswer('wp_safe_redirect', $args);
    }
}

if (! function_exists('wp_set_current_user')) {
    function wp_set_current_user(...$args)
    {
        return wpAnswer('wp_set_current_user', $args);
    }
}

if (! function_exists('wp_set_script_translations')) {
    function wp_set_script_translations(...$args)
    {
        return wpAnswer('wp_set_script_translations', $args);
    }
}

if (! function_exists('wp_sitemaps_get_max_urls')) {
    function wp_sitemaps_get_max_urls(...$args)
    {
        return wpAnswer('wp_sitemaps_get_max_urls', $args);
    }
}

if (! function_exists('wp_style_add_data')) {
    function wp_style_add_data(...$args)
    {
        return wpAnswer('wp_style_add_data', $args);
    }
}

if (! function_exists('wp_unslash')) {
    function wp_unslash(...$args)
    {
        return wpAnswer('wp_unslash', $args, $args[0]);
    }
}

if (! function_exists('wp_upload_dir')) {
    function wp_upload_dir(...$args)
    {
        return wpAnswer('wp_upload_dir', $args);
    }
}

if (! function_exists('wp_verify_nonce')) {
    function wp_verify_nonce(...$args)
    {
        return wpAnswer('wp_verify_nonce', $args);
    }
}

if (! function_exists('wpautop')) {
    function wpautop(...$args)
    {
        return wpAnswer('wpautop', $args);
    }
}

if (! class_exists('WP_Query', false)) {
    // WordPress allows dynamic properties on WP_Query too
    #[AllowDynamicProperties]
    class WP_Query
    {
        public array $posts = [];

        public int $post_count = 0;

        public int $found_posts = 0;

        public int $max_num_pages = 0;

        public $tax_query = null;

        public $meta_query = null;

        public bool $is_singular = false;

        public bool $is_tax = false;

        public bool $is_attachment = false;

        public bool $is_page = false;

        public bool $is_admin = false;

        public bool $main = false;

        public bool $is_search = false;

        public bool $is_category = false;

        public bool $is_tag = false;

        public bool $is_post_type_archive = false;

        public function __construct(public array $query_vars = []) {}

        public function get($key, $default = '')
        {
            return $this->query_vars[$key] ?? $default;
        }

        public function set($key, $value)
        {
            $this->query_vars[$key] = $value;
        }

        public function is_main_query()
        {
            return $this->main;
        }

        public function is_search()
        {
            return $this->is_search;
        }

        public function is_category()
        {
            return $this->is_category;
        }

        public function is_tag()
        {
            return $this->is_tag;
        }

        public function is_tax()
        {
            return $this->is_tax;
        }

        public function is_post_type_archive()
        {
            return $this->is_post_type_archive;
        }
    }
}

if (! class_exists('WP_Term_Query', false)) {
    class WP_Term_Query
    {
        public array $query_vars = [];
    }
}

if (! class_exists('WP_Error', false)) {
    class WP_Error
    {
        public function __construct(public string $code = '', public string $message = '', public mixed $data = null) {}

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_data(): mixed
        {
            return $this->data;
        }
    }
}

if (! class_exists('WP_REST_Request', false)) {
    class WP_REST_Request implements ArrayAccess
    {
        private string $body = '';

        private array $headers = [];

        public function __construct(private array $params = [], private string $method = 'GET') {}

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function has_param(string $key): bool
        {
            return array_key_exists($key, $this->params);
        }

        public function get_params(): array
        {
            return $this->params;
        }

        public function get_query_params(): array
        {
            return $this->params;
        }

        public function get_body_params(): array
        {
            return $this->params;
        }

        public function get_json_params(): array
        {
            return $this->params;
        }

        public function get_method(): string
        {
            return $this->method;
        }

        public function set_body(string $body): void
        {
            $this->body = $body;
        }

        public function get_body(): string
        {
            return $this->body;
        }

        public function set_header(string $key, string $value): void
        {
            $this->headers[strtolower($key)] = $value;
        }

        public function get_header(string $key): ?string
        {
            return $this->headers[strtolower($key)] ?? null;
        }

        public function offsetExists(mixed $offset): bool
        {
            return $this->has_param((string) $offset);
        }

        public function offsetGet(mixed $offset): mixed
        {
            return $this->get_param((string) $offset);
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
            $this->params[$offset] = $value;
        }

        public function offsetUnset(mixed $offset): void
        {
            unset($this->params[$offset]);
        }
    }
}

if (! class_exists('WP_REST_Response', false)) {
    class WP_REST_Response
    {
        private array $headers = [];

        public function __construct(public mixed $data = null, public int $status = 200) {}

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }

        public function get_headers(): array
        {
            return $this->headers;
        }
    }
}

if (! class_exists('WP_CLI', false)) {
    // Messages are recorded; error() stops the command, as it does in WP-CLI
    class WP_CLI
    {
        public static function __callStatic(string $method, array $args): mixed
        {
            $result = wpAnswer("WP_CLI::{$method}", $args);

            if ($method === 'error' && ($args[1] ?? true) !== false) {
                throw new RuntimeException((string) $args[0]);
            }

            return $result;
        }
    }
}

foreach (['WP_User', 'WP_Post_Type', 'WP_Taxonomy', 'WP_Block'] as $class) {
    if (! class_exists($class, false)) {
        eval("#[AllowDynamicProperties] class {$class} {}");
    }
}

if (! class_exists('WP', false)) {
    #[AllowDynamicProperties]
    class WP
    {
        public string $request = '';

        /** @var list<string> */
        public array $public_query_vars = [];
    }
}
