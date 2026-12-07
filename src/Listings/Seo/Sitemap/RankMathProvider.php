<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Listings\Seo\Sitemap;

use RankMath\Sitemap\Providers\Provider;
use RankMath\Sitemap\Router;

/**
 * The listings' views in Rank Math's sitemaps: meiliscout-listing-sitemap.xml.
 * Loaded only when Rank Math is (Sitemaps::rankMath()).
 */
final class RankMathProvider implements Provider
{
    /**
     * @param  string  $type
     */
    public function handles_type($type): bool
    {
        return $type === Sitemaps::TYPE;
    }

    /**
     * @param  int  $max_entries
     * @return list<array{loc: string, lastmod: string}>
     */
    public function get_index_links($max_entries): array
    {
        $pages = (int) ceil(count(SitemapEntries::all()) / max(1, (int) $max_entries));
        $links = [];

        for ($page = 1; $page <= $pages; $page++) {
            $links[] = [
                'loc' => Router::get_base_url(Sitemaps::TYPE.'-sitemap'.($page > 1 ? $page : '').'.xml'),
                'lastmod' => gmdate(DATE_W3C),
            ];
        }

        return $links;
    }

    /**
     * @param  string  $type
     * @param  int  $max_entries
     * @param  int  $current_page
     * @return list<array{loc: string}>
     */
    public function get_sitemap_links($type, $max_entries, $current_page): array
    {
        $entries = array_slice(SitemapEntries::all(), (max(1, (int) $current_page) - 1) * (int) $max_entries, (int) $max_entries);

        return array_map(fn (array $entry): array => ['loc' => $entry['loc']], $entries);
    }
}
