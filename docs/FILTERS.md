# MeiliScout - Filters and Configuration

## Available Filters

### meiliscout/skip_indexing
Temporarily disable all indexing operations (useful during imports).

```php
// Disable indexing during import
add_filter('meiliscout/skip_indexing', '__return_true');
// Your import code...
remove_filter('meiliscout/skip_indexing', '__return_true');
```

### meiliscout/bulk_batch_size
Configure batch size for bulk indexing (default: the "Contents per batch" setting, 500).

```php
// Increase for servers with more RAM
add_filter('meiliscout/bulk_batch_size', fn() => 10000);
```

### meiliscout/async_indexing_delay
Delay in seconds before async queue processing (default: 300).

```php
// Reduce delay to 1 minute
add_filter('meiliscout/async_indexing_delay', fn() => 60);
```

### meiliscout/log_directory
Customize log directory location.

```php
// Use /tmp to avoid S3 issues
add_filter('meiliscout/log_directory', fn() => '/tmp/meiliscout-logs');
```

### meiliscout/indexables
Replace default indexables.

```php
add_filter('meiliscout/indexables', function($indexables) {
    return [new CustomPostIndexable()];
});
```

An indexable's `getIndexSettings()` is what queries rely on. Start from the parent's settings and add to them: queries read back what the index pushed last, and fall back to MySQL when it lacks a field they need. Keep `ID`, `post_parent` and `taxonomies` in `displayedAttributes` (`get_terms()` with `object_ids`, `fields => 'id=>parent'`), `post_title`, `post_excerpt` and `content_text` in `searchableAttributes` (`search_columns`), and `pagination.maxTotalHits` no lower than `IndexSettings::maxTotalHits()`: a query without LIMIT stops at the lower of the two.

### meiliscout/post_single_indexer
Replace default PostSingleIndexer.

```php
add_filter('meiliscout/post_single_indexer', fn() => new CustomPostIndexer());
```

### meiliscout/register_async_queue_processor
Control async queue processor registration.

```php
// Disable default processor to use custom one
add_filter('meiliscout/register_async_queue_processor', '__return_false');
```

### meiliscout/post/should_index

Leaves posts of an indexed type and status out of the posts index: `false` and the post is never written; a post left out once indexed is removed the next time it is saved (or indexed again), and by the next full indexation, rebuilt (`--clear`) or updated in place.

```php
// Child pages of the "store" type: thousands of posts no search or listing reads
add_filter('meiliscout/post/should_index', function (bool $index, WP_Post $post): bool {
    return $index && ! ($post->post_type === 'store' && (int) $post->post_parent !== 0);
}, 10, 2);
```

A post left out is out of **every query Meilisearch serves**: a `WP_Query` that MySQL would answer with it gets the others only. Leave out posts no query served by Meilisearch needs (here, queries asking for `'post_parent' => 0`), or keep those queries on MySQL (`'use_meilisearch' => false`). The counts the checks compare with MySQL (`wp meiliscout check-listings`) count them out too.

### meiliscout/post/thumbnail_size, meiliscout/post/thumbnail

The featured image indexed in each post's `thumbnail` field (schema 6). `meiliscout/post/thumbnail_size` (default `'thumbnail'`) is the registered size read for it; `meiliscout/post/thumbnail` receives the document `['url' => …, 'width' => …, 'height' => …, 'alt' => …]` (or null) and the `WP_Post`, and returns the same shape, or null for none. A change needs a new indexation.

### meiliscout/suggest/template, meiliscout/suggest/load_styles

`meiliscout/suggest/template` receives a source's compiled template `['markup' => …, 'fields' => […], 'js' => name|null]`, the `SuggestSource` and the `SuggestDefinition`, and returns another: the markup of one suggestion (one root element, bound to `context.hit`), the index fields it reads, and the name of its JavaScript template (then without markup). `meiliscout/suggest/load_styles` (default true) says whether the default look is loaded.

### meiliscout/suggest/token_lifetime

How long a search field's tenant token lasts, in seconds (default a day, at least an hour). Receives the `SuggestDefinition`.

### meiliscout/meta_fields, meiliscout/meta_field_providers

The custom fields known by name (ACF, Meta Box, WooCommerce, declared ones), and where they come from.
`meiliscout/meta_fields` filters the list (`MetaField` instances or arrays with `key`, `label`, `group`, `source`, `type`, `post_types`);
`meiliscout/meta_field_providers` the providers (`FieldProvider` instances). See [FIELDS.md](FIELDS.md).

```php
add_filter('meiliscout/meta_fields', function (array $fields) {
    $fields[] = ['key' => 'budget', 'label' => 'Project › Budget', 'group' => 'Studio', 'type' => 'number'];

    return $fields;
});
```

### meiliscout/term/displayed_attributes

The fields the taxonomies index returns (default `['*']`; while browsers search it, a term's own fields, never its metas).

### meiliscout/post/displayed_attributes
Restrict which fields Meilisearch may return. Defaults to `['*']`; while front
listings are on, to their public fields ([LISTINGS.md](LISTINGS.md#public-fields)).

```php
// Keep the columns QueryIntegration needs to rebuild WP_Post, or listings break.
add_filter('meiliscout/post/displayed_attributes', function (array $attributes, array $metaKeys) {
    return [
        'ID', 'post_title', 'post_name', 'post_excerpt', 'post_status', 'post_type',
        'post_date', 'post_modified', 'post_parent', 'menu_order', 'comment_count',
        'url', 'terms',
        ...array_map(fn ($key) => "metas.{$key}", $metaKeys),
    ];
}, 10, 2);
```

### meiliscout/post/max_values_per_facet
How many values of a field the posts index counts in a facet distribution
(Meilisearch's `faceting.maxValuesPerFacet`). Defaults to 100, Meilisearch's own;
1,000 while front listings are on, whose facets offer the values counted. A
settings update of the index, no re-indexation.

```php
add_filter('meiliscout/post/max_values_per_facet', fn () => 3000);
```

### meiliscout/reindex_on_meta_change
Decide whether a changed post meta key re-indexes the post. By default, only the
selected meta keys do; with none selected, every key except WordPress internals
(`_edit_lock`, `_wp_old_slug`...) does.

```php
// An indexable whose documents read the variation prices
add_filter('meiliscout/reindex_on_meta_change', function (bool $reindex, string $metaKey, int $postId) {
    return $reindex || $metaKey === '_price';
}, 10, 3);
```

Changes are indexed once per post, at the end of the request (or by the async
queue when `MEILISCOUT_ASYNC_INDEXING` is on), however many hooks they fire.

### meiliscout/http_client_options
Options of the Symfony HttpClient that sends the Meilisearch requests
(defaults to `['timeout' => 10]`, the timeout being the admin's setting).

```php
add_filter('meiliscout/http_client_options', fn (array $options) => [
    ...$options,
    'timeout' => 5,
    'proxy' => 'http://proxy.internal:3128',
]);
```

### meiliscout/index_prefix
Prefix of the index names (`{prefix}_posts`, `{prefix}_taxonomies`). Defaults to
`MEILI_INDEX_PREFIX`, or to the site's domain (plus the blog id on multisite), so
that sites sharing a Meilisearch instance, a staging copy included, never write
to the same indexes. Return `''` for no prefix.

```php
add_filter('meiliscout/index_prefix', fn () => 'shop');
```

Changing the prefix calls for a full indexation: until then, searches keep
reading the previous indexes (see "Upgrading to 2.0").

### meiliscout/embedders
Every embedder, by base index name then by name, as `meiliscout_register_embedder()`
declared them. Their settings are pushed with the index's. See [EMBEDDERS.md](EMBEDDERS.md).

```php
add_filter('meiliscout/embedders', function (array $embedders) {
    unset($embedders['posts']['mistral']);

    return $embedders;
});
```

### meiliscout/index_settings
The settings pushed to an index, after its embedders are added: for a setting no
indexable sets. Receives the settings, the base index name and the name pushed to.

```php
add_filter('meiliscout/index_settings', fn (array $settings, string $base) => $base === 'posts' ? [...$settings, 'searchCutOffMs' => 1500] : $settings, 10, 2);
```

## Queries

How a `WP_Query` is translated, and when it runs on MySQL instead: [WP_QUERY.md](WP_QUERY.md).

### meiliscout/skip_query_integration
Keeps a query the settings cover on MySQL (`use_meilisearch` wins either way).

```php
add_filter('meiliscout/skip_query_integration', fn ($skip, WP_Query $query) => $skip || $query->get('post_type') === 'event', 10, 2);
```

### meiliscout/integrate_query
The last word on whether Meilisearch serves a query that did not ask (default: Settings › Queries).

```php
add_filter('meiliscout/integrate_query', fn ($integrate, WP_Query $query) => $integrate || $query->is_author(), 10, 2);
```

### meiliscout/supported_query_vars
Query vars Meilisearch can serve a query with. A query var MeiliScout does not
know sends the query to MySQL; add a plugin's var when the plugin only uses it
to build a `tax_query` or a `meta_query`.

```php
add_filter('meiliscout/supported_query_vars', fn (array $vars) => [...$vars, 'lang']);
```

### meiliscout/ignored_sql_filters

The SQL filters of `WP_Query` that do not stop Meilisearch from serving a query. A plugin changing a query's SQL through `posts_where`, `posts_clauses`... sends it to MySQL (`sql_filter:<hook>`), unless its callback is listed here: a hook name (every callback on it), a callback's name (`'my_function'`, `'My_Class::method'`) or the closure itself. List a callback whose change the site translates in `meiliscout/search_params`. Default: empty.

```php
add_filter('meiliscout/ignored_sql_filters', fn (array $ignored) => [...$ignored, 'My_Plugin::posts_where']);
```

### meiliscout/skip_term_query_integration, meiliscout/integrate_term_query

As `meiliscout/skip_query_integration` and `meiliscout/integrate_query`, for `get_terms()` calls that do not ask with `use_meilisearch`. They get the `WP_Term_Query`. See [TERM_QUERY.md](TERM_QUERY.md).

### meiliscout/ignored_term_sql_filters

As `meiliscout/ignored_sql_filters`, for `terms_clauses`, `list_terms_exclusions`, `get_terms_orderby` and `get_terms_fields`.

### meiliscout/term/ranking_rules

The ranking rules of the taxonomies index. Default: `['sort', 'words', 'typo', 'proximity', 'attribute', 'exactness']`, `sort` first so that an order is followed strictly.

### meiliscout/term/document

The document of a term, before it is sent. Gets the document and the `WP_Term`.

### meiliscout/search_params
The parameters of the Meilisearch search a query becomes.

```php
add_filter('meiliscout/search_params', function (array $params) {
    $params['showRankingScore'] = true;

    return $params;
});
```

### meiliscout/hydrate_from_documents
Builds the `WP_Post` objects from the documents instead of loading them from the
database (default: false). Saves a query on the primary key, but the posts are
as fresh as the index, and protected posts lose their content. Ignored while the
posts index does not return every column of a post (`displayedAttributes`
narrowed, front listings on): the posts are loaded from the database.

```php
add_filter('meiliscout/hydrate_from_documents', '__return_true');
```

### meiliscout/search_memo
Keeps Meilisearch's answers for the rest of the request (default: true): the
same search asked twice, such as a Query Loop's query run again by each of its
pagination blocks, reaches Meilisearch once. Forgotten when a post or its terms
change during the request (`clean_post_cache`, `clean_object_term_cache`).
`$query->meiliscout['memo']` counts the answers a query took from it.

```php
add_filter('meiliscout/search_memo', '__return_false');
```

### meiliscout/max_total_hits
Results a search can reach (default: Settings › Advanced › Maximum results per
query, 10,000). Sent with the index settings: changed by the next indexation.

### meiliscout/php_order_limit
Results put in order in PHP for `orderby` `rand`, `post__in`, `post_name__in` and
`post_parent__in` (default: 1000). Beyond, the query runs on MySQL.

### meiliscout/post/ranking_rules
Ranking rules of the posts index (default: `sort` first, then Meilisearch's
own). With `sort` first, a search with an explicit `orderby` follows it
strictly; a search without one is ranked by relevance as before.

```php
// Sorts only break ties between equally relevant posts
add_filter('meiliscout/post/ranking_rules', fn () => ['words', 'typo', 'proximity', 'attribute', 'sort', 'exactness']);
```

### meiliscout/debug_header
Whether the `X-MeiliScout: served | fallback:<reason>` header is sent with the
main query (default: `WP_DEBUG`, or an administrator).

```php
add_filter('meiliscout/debug_header', '__return_false');
```

### meiliscout/indexable_post_statuses
Statuses of the posts sent to the index (default: `publish`, plus `private` with
Content › Index private content). A status added here is used by queries once a
full indexation sent its posts.

## Actions

### meiliscout/reindex_post
Re-indexes a post whose document changed while the post itself was not saved,
such as a product whose variations changed. Runs at the end of the request, or
on the async queue, like any real-time task.

```php
do_action('meiliscout/reindex_post', $productId);
```

### meiliscout/schedule_indexation
Schedules one full indexation on WP-Cron, in place (the indexes are not
emptied). A second call while one is waiting does nothing.

```php
do_action('meiliscout/schedule_indexation');
```

## Dependent documents

An indexable can bring documents of its own along with each item, such as one
document per product variant: implement `Pollora\MeiliScout\Contracts\HasDependentDocuments`.

- `dependentDocuments(array $document, mixed $item): array` returns them, given
  the item's finished document.
- `dependentDocumentsFilter(array $itemIds): ?string` returns a Meilisearch filter
  matching every dependent document of these items (null when none can have any).

They are written with the item's document, and the ones the item no longer
brings are deleted. Dependent documents must carry the `taxonomies` field like
any post document, and the attributes the filter uses (`ID` included) must be
filterable, or stale ones are never deleted.

## Query Variables

| Variable | Description |
|----------|-------------|
| `use_meilisearch` | Run this `WP_Query` on Meilisearch (`true`), or keep it on MySQL whatever the settings (`false`). What happened is in `$query->meiliscout` |
| `meilisearch_facets` | Facets to compute, e.g. `['taxonomies.category.slug']`; the distribution lands in `$query->facet_distribution`. None by default: facets cost on every search |
| `meiliscout_hybrid` | A hybrid search: `['embedder' => 'mistral', 'semanticRatio' => 0.5, 'rankingScoreThreshold' => null]`. Ignored without `s`; by keywords on Meilisearch when the embedder fails. See [EMBEDDERS.md](EMBEDDERS.md) |

## Admin settings

Set in MeiliScout › Settings and Content, stored as `meiliscout/<name>` options:

| Option | Description |
|--------|-------------|
| `realtime_indexing` | `shutdown` (default), `async` or `off`: only full indexations update the indexes |
| `http_timeout` | Seconds to wait for Meilisearch (default: 10) |
| `bulk_batch_size` | Contents sent per request by full indexations (default: 500) |
| `searchable_attributes` | Fields searched, most important first. Unset: every field (`*`) |
| `meili_index_prefix` | Prefix of the index names, unless `MEILI_INDEX_PREFIX` is set |
| `query_integration` | Queries served without asking: `search`, `archives`, `rest_search`, `admin` (all off by default) |
| `max_total_hits` | Results a search can reach (default: 10,000) |
| `contains_filter` | Whether `meta_query` `LIKE` uses Meilisearch's `CONTAINS` (follows the instance's experimental feature) |
| `index_private` | Whether private posts are indexed (default: off) |

Documents carry `content_text`, the post content without markup, block
comments or shortcodes: the field to search rather than `post_content`.

## Upgrading to 2.0

2.0 changes the documents and the index names:

- Terms are grouped by taxonomy, in `taxonomies.<taxonomy>`, and taxonomy
  filters use them. The flat `terms` list matched a term's taxonomy and slug
  independently: a tag named `news` satisfied a `category = news` filter. It
  stays in the documents, but is no longer filterable.
- A `tax_query` on a hierarchical taxonomy includes the child terms, as in
  WordPress (`'include_children' => false` to opt out).
- Indexes are prefixed: `posts` becomes `{prefix}_posts`.

Nothing breaks on update. Searches keep reading the previous indexes, in the
previous format, and saved content is written to both, until a full
indexation (admin, or `wp meiliscout index`) builds the new indexes and moves
searches to them. An admin notice says so until then, then offers to delete
the previous indexes. If your search API key is restricted to some indexes,
give it access to the new names first.

Facets are no longer computed on every query: ask for them with
`meilisearch_facets`.

Documents also carry fields for `WP_Query` arguments (posts schema 3: ids,
authors, parents, dates as timestamps and parts, `post_title_sort`; schema 4:
every value of a meta key, empty ones included, and the title and comment
statuses filterable). Queries using them run on MySQL until the full
indexation is done. Each index has its own format version: `wp meiliscout
status` shows them, and a full indexation moves only the indexes it rebuilt. A query Meilisearch cannot
answer as MySQL would now runs on MySQL instead of returning other posts: see
[WP_QUERY.md](WP_QUERY.md). Posts are loaded from the database rather than
built from the documents (`meiliscout/hydrate_from_documents` to go back).

## Environment Variables

| Variable | Description |
|----------|-------------|
| `MEILISCOUT_ASYNC_INDEXING` | Real-time indexing on the async queue (`true`) or at the end of the request (`false`); locks the admin's setting |
| `MEILI_HOST`, `MEILI_KEY`, `MEILI_SEARCH_KEY` | Connection; each one locks its admin field |
| `MEILI_INDEX_PREFIX` | Prefix of the index names (default: the site's domain) |

## WP-CLI Commands

```bash
# Standard indexing (also migrates the indexes when needed)
wp meiliscout index

# Rebuild the indexes from scratch, searches staying available meanwhile
wp meiliscout index --clear

# Indexes read and written, pending migration
wp meiliscout status

# Delete the indexes searches no longer read since a migration
wp meiliscout delete-legacy-indexes

# Chunked indexing for large sites
wp meiliscout index --chunk-size=50000 --clear

# Purge indices
wp meiliscout index --purge

# Run queries on MySQL and on Meilisearch, and compare (exit code 1 on a difference)
wp meiliscout check-queries
wp meiliscout check-queries --case=tax_query
wp meiliscout check-queries --args='{"post_type":"page","orderby":"menu_order"}'
```

## High-Volume Site Configuration

```php
// In your theme's functions.php or a mu-plugin
add_filter('meiliscout/bulk_batch_size', fn() => 10000);
add_filter('meiliscout/log_directory', fn() => '/tmp/meiliscout-logs');
```

Enable async mode in `.env`:
```
MEILISCOUT_ASYNC_INDEXING=true
```

### meiliscout/listings/token_lifetime
How long the tenant token of a front listing lasts, in seconds (default a day,
at least an hour). Tokens expire on the hour, so that pages cached within the
same hour carry the same one. See [LISTINGS.md](LISTINGS.md#tokens-and-the-listings-key).

```php
add_filter('meiliscout/listings/token_lifetime', fn (int $lifetime, $listing) => 6 * HOUR_IN_SECONDS, 10, 2);
```

### meiliscout/listings/card
A front listing's card, in the `fragment` and `page` transports, after its
definition's `card` rendered it.

```php
add_filter('meiliscout/listings/card', fn (string $html, WP_Post $post, $listing) => $html, 10, 3);
```

### meiliscout/listings/blade, meiliscout/listings/twig
The engines of the `blade:` and `twig:` cards of front listings, when the site
has no Blade application (Pollora, Acorn) or no Timber: a
`Illuminate\Contracts\View\Factory`, a `Twig\Environment`. See
[LISTINGS.md](LISTINGS.md#cards).

### meiliscout/listings/load_styles, meiliscout/listings/theme_colors
Whether the front listings' default look is loaded (default: Settings ›
Listings › Default styles), and its colors by token (`accent`,
`accent-contrast`, `text`, `muted`, `background`, `border`). See
[LISTINGS.md](LISTINGS.md#styles).

```php
add_filter('meiliscout/listings/theme_colors', fn (array $colors) => ['accent' => 'var(--brand-500)'] + $colors);
```

### meiliscout/listings/seo_view, meiliscout/listings/seo_adapter, meiliscout/listings/structured_data, meiliscout/listings/seo_locale
The SEO of front listings: the view of a listing's page (a `SeoView`: indexable,
canonical, adjacent pages, its SEO rule's fields), the adapter writing it through
the SEO plugin in use, the structured data of an indexable view, and the
language SEO rules are looked up in. See [LISTINGS.md](LISTINGS.md#seo).

```php
// No structured data on the listings
add_filter('meiliscout/listings/structured_data', fn (array $graph) => []);

// Rules looked up in Polylang's language until listings know languages
add_filter('meiliscout/listings/seo_locale', fn (string $locale) => function_exists('pll_current_language') ? (string) pll_current_language('locale') : $locale);
```

### meiliscout/post/term_reader, meiliscout/post/filterable_attributes, meiliscout/fallback_reason, meiliscout/indexes_activated
For integrations (WPML uses all four): a callable that runs the reading of
posts' terms at indexing (WPML: without its adjustment to the current
language); the posts index's filterable attributes (a field the integration
writes in the documents); a reason to run a query on MySQL; an action once a
full indexation's indexes are active.

### meiliscout/listings/language_adapter
The front listings' multilingual plugin: a `LanguageAdapter` (Polylang's,
WPML's, or none). See [LISTINGS.md](LISTINGS.md#languages).
