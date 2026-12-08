<?php

declare(strict_types=1);

// The parent types of the sitemap providers, declared when a test asks for them
// (never when the file loads): Sitemaps adds a provider only when they exist.

namespace Pollora\MeiliScout\Tests\SeoArea;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Language\Polylang;

function declareSitemapPlugins(): void
{
    if (! class_exists('WP_Sitemaps_Provider', false)) {
        eval('abstract class WP_Sitemaps_Provider { protected $name = ""; protected $object_type = ""; }');
    }

    if (! interface_exists('WPSEO_Sitemap_Provider', false)) {
        eval('interface WPSEO_Sitemap_Provider { public function handles_type($type); public function get_index_links($max_entries); public function get_sitemap_links($type, $max_entries, $current_page); }
            class WPSEO_Sitemaps_Router { public static function get_base_url($page) { return "https://example.test/".$page; } }');
    }

    if (! interface_exists('RankMath\Sitemap\Providers\Provider', false)) {
        eval('namespace RankMath\Sitemap\Providers { interface Provider { public function handles_type($type); public function get_index_links($max_entries); public function get_sitemap_links($type, $max_entries, $current_page); } }
            namespace RankMath\Sitemap { class Router { public static function get_base_url($page) { return "https://example.test/rm/".$page; } } }');
    }

    if (! function_exists('wp_register_sitemap_provider')) {
        eval('function wp_register_sitemap_provider($name, $provider) { return wpAnswer("wp_register_sitemap_provider", [$name, $provider]); }');
    }
}

/**
 * Polylang answering that language to the listings' adapter. Declared in the
 * adapter's namespace, so that function_exists('pll_current_language') stays
 * false for the rest of the suite.
 */
function polylangServes(string $language): void
{
    if (! function_exists('Pollora\MeiliScout\Listings\Language\pll_current_language')) {
        eval('namespace Pollora\MeiliScout\Listings\Language; function pll_current_language() { return $GLOBALS["seo_area_pll"] ?? (function_exists("\\pll_current_language") ? \\pll_current_language() : false); }');
    }

    $GLOBALS['seo_area_pll'] = $language;
    Languages::use(new Polylang);
}
