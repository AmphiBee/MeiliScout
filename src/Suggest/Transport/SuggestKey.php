<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Suggest\Transport;

use Meilisearch\Client;
use Pollora\MeiliScout\Config\Settings;
use Pollora\MeiliScout\Documents\ItemSync;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Indexables\TaxonomyIndexable;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexNames;

/**
 * The Meilisearch key the suggest fields' tenant tokens are signed with:
 * search only, on the posts and taxonomies indexes and the other plugins'
 * indexes (meiliscout/indexables), which a token opens only to the fields
 * reading them. Its own key, apart
 * from the site's search key and from the front listings' key (a leak or a
 * rotation of one never touches the others).
 *
 * Rotating it creates a key with another uid: Meilisearch derives a key from
 * its uid, so one created again with the same uid would bring the old tokens
 * back to life.
 */
final class SuggestKey
{
    private const string SETTING = 'suggest_key';

    /**
     * After a failed creation, how long before trying again.
     */
    private const RETRY = 5 * MINUTE_IN_SECONDS;

    /**
     * The indexes the key may search: the ones searches read now, and the
     * other plugins' indexes some field reads (their base names).
     *
     * @param  list<string>  $bases  Other plugins' indexes (meiliscout/indexables) a field reads
     * @return list<string>
     */
    public static function indexes(array $bases = []): array
    {
        $indexes = [IndexNames::active('posts'), IndexNames::active('taxonomies')];

        foreach ($bases as $base) {
            $indexes[] = IndexNames::active($base);
        }

        return array_values(array_unique($indexes));
    }

    /**
     * The key, made or replaced only when it cannot search an index the field
     * needs. A key that searches more is kept, so fields reading different
     * indexes never replace each other's key; a replacement keeps the other
     * plugins' indexes still declared.
     *
     * @param  list<string>  $bases  Other plugins' indexes (meiliscout/indexables) the field reads
     * @return array{uid: string, key: string}|null
     */
    public static function get(array $bases = []): ?array
    {
        $saved = Settings::get(self::SETTING);
        $indexes = self::indexes($bases);
        $savedIndexes = self::savedIndexes($saved);

        if (is_array($saved) && isset($saved['uid'], $saved['key']) && array_diff($indexes, $savedIndexes) === []) {
            return ['uid' => (string) $saved['uid'], 'key' => (string) $saved['key']];
        }

        if (get_transient('meiliscout_suggest_key_failed')) {
            return null;
        }

        // The indexes changed (a migration activated new ones, a field reads another plugin's): a key for them replaces the old one
        return self::create(self::stillSearched([...$indexes, ...$savedIndexes], $bases), is_array($saved) ? ($saved['uid'] ?? null) : null);
    }

    /**
     * The key saved, without making one: its uid and the indexes it searches.
     *
     * @return array{uid: string, indexes: list<string>}|null
     */
    public static function saved(): ?array
    {
        $saved = Settings::get(self::SETTING);

        return is_array($saved) && isset($saved['uid'], $saved['indexes'])
            ? ['uid' => (string) $saved['uid'], 'indexes' => array_values(array_map(strval(...), (array) $saved['indexes']))]
            : null;
    }

    /**
     * Replaces the key: every token signed with the previous one is refused.
     *
     * @return array{uid: string, key: string}|null
     */
    public static function rotate(): ?array
    {
        $saved = Settings::get(self::SETTING);
        $savedIndexes = self::savedIndexes($saved);
        delete_transient('meiliscout_suggest_key_failed');

        return self::create(self::stillSearched([...self::indexes(), ...$savedIndexes], []), is_array($saved) ? ($saved['uid'] ?? null) : null);
    }

    /**
     * The indexes the saved key searches.
     *
     * @return list<string>
     */
    private static function savedIndexes(mixed $saved): array
    {
        return is_array($saved) ? array_values(array_map(strval(...), (array) ($saved['indexes'] ?? []))) : [];
    }

    /**
     * Of some indexes, the ones a key should still search: the posts and
     * taxonomies indexes in use, and the other plugins' indexes still
     * declared through meiliscout/indexables.
     *
     * @param  list<string>  $indexes
     * @param  list<string>  $bases  Other plugins' indexes the field reads
     * @return list<string>
     */
    private static function stillSearched(array $indexes, array $bases): array
    {
        $searchable = self::indexes($bases);

        foreach (ItemSync::indexables() as $indexable) {
            if (! $indexable instanceof PostIndexable && ! $indexable instanceof TaxonomyIndexable) {
                $searchable[] = IndexNames::active(IndexNames::baseOf($indexable->getIndexName()));
            }
        }

        return array_values(array_unique(array_intersect($indexes, $searchable)));
    }

    /**
     * @param  list<string>  $indexes
     * @return array{uid: string, key: string}|null
     */
    private static function create(array $indexes, ?string $previous): ?array
    {
        $admin = ClientFactory::getClient();

        if (! $admin instanceof Client) {
            return null;
        }

        try {
            $uid = wp_generate_uuid4();
            $admin->createKey([
                'uid' => $uid,
                'name' => 'MeiliScout suggest',
                'description' => 'Signs the tenant tokens of the search fields with suggestions (search on the posts, taxonomies and other plugins\' indexes).',
                'actions' => ['search'],
                'indexes' => $indexes,
                'expiresAt' => null,
            ]);
            $key = $admin->getKey($uid)->getKey();
        } catch (\Throwable $throwable) {
            error_log('MeiliScout: could not create the suggest key: '.$throwable->getMessage());
            set_transient('meiliscout_suggest_key_failed', 1, self::RETRY);

            return null;
        }

        if ($previous !== null && $previous !== $uid) {
            try {
                $admin->deleteKey($previous);
            } catch (\Throwable) {
                // Already gone
            }
        }

        update_option('meiliscout/'.self::SETTING, ['uid' => $uid, 'key' => $key, 'indexes' => $indexes], false);

        return ['uid' => $uid, 'key' => (string) $key];
    }
}
