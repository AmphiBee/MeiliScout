<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Services;

use function apply_filters;
use function get_option;

use Meilisearch\Endpoints\Indexes;
use Pollora\MeiliScout\Config\Settings;
use Pollora\MeiliScout\Embedders\Embedders;

use function update_option;

/**
 * Pushes an index's settings to Meilisearch, remembering what was last pushed.
 *
 * Every settings update is a task Meilisearch queues and, when a filterable or
 * sortable attribute changes, a re-index of the whole index. Real-time indexing
 * used to send them on every save: it now sends them only when they changed.
 */
final class IndexSettings
{
    /**
     * Results a search can reach, by default: Meilisearch's own default is 1000.
     */
    public const int DEFAULT_MAX_TOTAL_HITS = 10000;

    /**
     * Option prefix under which the fingerprint of the last pushed settings is kept.
     */
    private const string OPTION_PREFIX = 'meiliscout/index_settings_hash/';

    /**
     * Option prefix under which the attributes an index returns and searches, and its pagination, are kept as last pushed.
     */
    private const string ATTRIBUTES_OPTION_PREFIX = 'meiliscout/index_attributes/';

    /**
     * The settings queries depend on: an indexable (a plugin's, through meiliscout/indexables) may narrow them.
     */
    private const array RECORDED = ['displayedAttributes', 'searchableAttributes', 'sortableAttributes', 'pagination'];

    /**
     * The most results a search can reach: posts_per_page -1 stops there, and so does paging.
     *
     * Set in the admin (Settings, Advanced); the meiliscout/max_total_hits filter has the last word.
     *
     * @return int<1, max>
     */
    public static function maxTotalHits(): int
    {
        $value = (int) Settings::get('max_total_hits', self::DEFAULT_MAX_TOTAL_HITS);

        return max(1, (int) apply_filters('meiliscout/max_total_hits', $value > 0 ? $value : self::DEFAULT_MAX_TOTAL_HITS));
    }

    /**
     * Applies the maximum number of results to the index searches read, without waiting for an indexation.
     */
    public static function pushMaxTotalHits(): void
    {
        try {
            ClientFactory::getClient()?->index(IndexNames::active('posts'))->updatePagination(['maxTotalHits' => self::maxTotalHits()]);
        } catch (\Throwable $throwable) {
            // The next indexation sends it with the other settings
            error_log('MeiliScout: could not update the maximum number of results: '.$throwable->getMessage());
        }
    }

    /**
     * The most results a search of this index reaches: an indexable may have pushed a lower maxTotalHits.
     */
    public static function reachable(string $indexName): int
    {
        $attributes = get_option(self::ATTRIBUTES_OPTION_PREFIX.$indexName, []);
        $pushed = is_array($attributes) ? ($attributes['pagination']['maxTotalHits'] ?? null) : null;

        return is_numeric($pushed) && (int) $pushed > 0 ? min(self::maxTotalHits(), (int) $pushed) : self::maxTotalHits();
    }

    /**
     * Pushes the settings, whatever was pushed before. Used by full indexations.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function push(Indexes $index, string $indexName, array $settings): void
    {
        self::send($index, $indexName, self::complete($indexName, $settings));
    }

    /**
     * Records settings an index already has, such as the ones a rebuilt index was swapped in with.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function remember(string $indexName, array $settings): void
    {
        self::record($indexName, self::complete($indexName, $settings));
    }

    /**
     * An indexable's settings with what is declared for its index: its embedders, and the meiliscout/index_settings filter.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function complete(string $indexName, array $settings): array
    {
        $base = IndexNames::baseOf($indexName);

        /**
         * Filters the settings pushed to an index (searchCutOffMs, a setting an indexable does not set...).
         *
         * @param  array<string, mixed>  $settings
         * @param  string  $base  The index's base name (posts, taxonomies, manual_chunks...)
         * @param  string  $indexName  The name it is pushed to
         */
        return (array) apply_filters('meiliscout/index_settings', Embedders::mergeInto($settings, $base), $base, $indexName);
    }

    /**
     * The attributes the index returns, as last pushed: every one (`*`) when unknown.
     *
     * @return list<string>
     */
    public static function displayed(string $indexName): array
    {
        return self::recorded($indexName, 'displayedAttributes') ?? ['*'];
    }

    /**
     * The attributes the index searches, as last pushed, or null when unknown.
     *
     * @return list<string>|null
     */
    public static function searchable(string $indexName): ?array
    {
        return self::recorded($indexName, 'searchableAttributes');
    }

    /**
     * The attributes the index sorts on, as last pushed, or null when unknown.
     *
     * @return list<string>|null
     */
    public static function sortable(string $indexName): ?array
    {
        return self::recorded($indexName, 'sortableAttributes');
    }

    /**
     * The first of the attributes a list of settings leaves out, or null when it covers them all.
     *
     * `*` covers every attribute, and an attribute its fields: `taxonomies` covers `taxonomies.category`.
     *
     * @param  list<string>  $list
     * @param  list<string>  $attributes
     */
    public static function firstUncovered(array $list, array $attributes): ?string
    {
        if (in_array('*', $list, true)) {
            return null;
        }

        foreach ($attributes as $attribute) {
            $covered = false;

            foreach ($list as $setting) {
                if ($attribute === $setting || str_starts_with($attribute, $setting.'.')) {
                    $covered = true;
                    break;
                }
            }

            if (! $covered) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * Pushes the settings only when they differ from the last ones pushed.
     *
     * @param  array<string, mixed>  $settings
     * @return bool Whether the settings were pushed
     */
    public static function pushIfChanged(Indexes $index, string $indexName, array $settings): bool
    {
        $settings = self::complete($indexName, $settings);

        if (get_option(self::OPTION_PREFIX.$indexName) === self::fingerprint($settings)) {
            return false;
        }

        self::send($index, $indexName, $settings);

        return true;
    }

    /**
     * @return list<string>|null
     */
    private static function recorded(string $indexName, string $setting): ?array
    {
        $attributes = get_option(self::ATTRIBUTES_OPTION_PREFIX.$indexName, []);
        $list = is_array($attributes) ? ($attributes[$setting] ?? null) : null;

        return is_array($list) ? array_values(array_filter($list, is_string(...))) : null;
    }

    /**
     * @param  array<string, mixed>  $settings  Completed settings
     */
    private static function send(Indexes $index, string $indexName, array $settings): void
    {
        $index->updateSettings(Embedders::withApiKeys($settings));
        self::record($indexName, $settings);
    }

    /**
     * @param  array<string, mixed>  $settings  Completed settings
     */
    private static function record(string $indexName, array $settings): void
    {
        update_option(self::OPTION_PREFIX.$indexName, self::fingerprint($settings), false);
        // Read by queries, hence autoloaded
        update_option(self::ATTRIBUTES_OPTION_PREFIX.$indexName, array_intersect_key($settings, array_flip(self::RECORDED)), true);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private static function fingerprint(array $settings): string
    {
        // A new API key is no reason to push the settings again
        return md5((string) json_encode(Embedders::withoutApiKeys($settings)));
    }
}
