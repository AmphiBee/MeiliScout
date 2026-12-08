<?php

/**
 * What WordPress's host provides and the plugin is analysed without: WP-CLI and
 * optional plugins. PHPStan reads these declarations (`scanFiles`); nothing
 * loads or runs this file.
 *
 * Each signature follows the source named above it. Only what the plugin
 * reaches is listed, so a new use of anything else is reported until it is added.
 */

declare(strict_types=1);

namespace {
    // The plugin's constants, defined in plugin.php
    define('MEILISCOUT_DIR_PATH', '');
    define('MEILISCOUT_DIR_URL', '');
    define('MEILISCOUT_VERSION', '');

    // wp-cli/wp-cli, php/class-wp-cli.php
    class WP_CLI
    {
        /**
         * @param  string  $name
         * @param  callable|class-string|object  $callable
         * @param  array<string, mixed>  $args
         * @return bool
         */
        public static function add_command($name, $callable, $args = []) {}

        /**
         * @param  string  $string
         * @return string
         */
        public static function colorize($string) {}

        /**
         * @param  string|WP_Error|Throwable  $message
         * @param  bool|int  $exit
         * @return ($exit is true ? never : null)
         */
        public static function error($message, $exit = true) {}

        /**
         * @param  int  $return_code
         * @return never
         */
        public static function halt($return_code) {}

        /** @param  string  $message */
        public static function line($message = ''): void {}

        /** @param  string  $message */
        public static function log($message): void {}

        /**
         * @param  string  $command
         * @param  array<string, mixed>  $options
         * @return mixed
         */
        public static function runcommand($command, $options = []) {}

        /** @param  string  $message */
        public static function success($message): void {}

        /** @param  string|WP_Error|Throwable  $message */
        public static function warning($message): void {}
    }

    // advanced-custom-fields 6.8, includes/acf-field-group-functions.php and acf-field-functions.php

    /**
     * @param  array<string, mixed>  $filter
     * @return array<int, array<string, mixed>>
     */
    function acf_get_field_groups($filter = []) {}

    /**
     * @param  int|string|array<string, mixed>  $parent
     * @return array<int, array<string, mixed>>
     */
    function acf_get_fields($parent) {}

    // meta-box 5.15, inc/functions.php and inc/field-registry.php

    class RWMB_Field_Registry
    {
        /** @return array<string, mixed> */
        public function get_by_object_type(string $object_type = 'post'): array {}
    }

    /**
     * Only the 'field' registry is asked for.
     *
     * @param  string  $type
     * @return RWMB_Field_Registry
     */
    function rwmb_get_registry($type) {}

    // polylang 3.8, src/api.php

    class PLL_Language
    {
        /** @var string */
        public $slug;

        /** @var string */
        public $locale;
    }

    class PLL_Model
    {
        /**
         * @param  mixed  $value
         * @return PLL_Language|false
         */
        public function get_language($value) {}
    }

    class PLL_Canonical
    {
        public function check_canonical_url(): void {}
    }

    class PLL_Base
    {
        /** @var PLL_Model */
        public $model;

        /** @var PLL_Language|null */
        public $curlang;

        /** @var PLL_Canonical|null */
        public $canonical;
    }

    /** @return PLL_Base */
    function PLL() {}

    /**
     * @param  string  $field
     * @return string|false
     */
    function pll_current_language($field = 'slug') {}

    /**
     * @param  string  $field
     * @return string|false
     */
    function pll_default_language($field = 'slug') {}

    /**
     * @param  array<string, mixed>  $args
     * @return string[]
     */
    function pll_languages_list($args = []) {}

    /**
     * @param  string  $post_type
     * @return bool
     */
    function pll_is_translated_post_type($post_type) {}

    /**
     * @param  string  $tax
     * @return bool
     */
    function pll_is_translated_taxonomy($tax) {}

    /**
     * @param  int  $post_id
     * @param  PLL_Language|string  $lang
     * @return int<0, max>
     */
    function pll_get_post($post_id, $lang = '') {}

    /**
     * @param  int  $term_id
     * @param  PLL_Language|string  $lang
     * @return int<0, max>
     */
    function pll_get_term($term_id, $lang = '') {}

    /**
     * @param  int  $post_id
     * @param  string  $field
     * @return string|false
     */
    function pll_get_post_language($post_id, $field = 'slug') {}

    /**
     * @param  int  $term_id
     * @param  string  $field
     * @return string|false
     */
    function pll_get_term_language($term_id, $field = 'slug') {}
}

namespace WP_CLI\Utils {
    // wp-cli/wp-cli, php/utils.php

    /**
     * @param  string  $format
     * @param  array<int, mixed>  $items
     * @param  array<int, string>|string  $fields
     */
    function format_items($format, $items, $fields): void {}

    /**
     * @param  array<string, mixed>  $assoc_args
     * @param  string  $flag
     * @param  mixed  $default
     * @return mixed
     */
    function get_flag_value($assoc_args, $flag, $default = null) {}
}

namespace Yoast\WP\SEO\Presentations {
    // wordpress-seo 28.6, src/presentations/indexable-presentation.php (magic properties)

    class Indexable_Presentation
    {
        /** @var string */
        public $rel_prev;

        /** @var string */
        public $rel_next;
    }
}
