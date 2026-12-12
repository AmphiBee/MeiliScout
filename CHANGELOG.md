# Changelog

## Unreleased

### Posts with a place

- `meiliscout_register_geo($postType, $source)` declares where the posts of a type keep their place: one meta key holding both coordinates (ACF's Google Map, Meta Box's map), or `['lat' => key, 'lng' => key]`. Their documents get `_geo`, which the posts index filters and sorts on, from the next full indexation. See [docs/GEO.md](docs/GEO.md).
- The `meiliscout_geo` query var keeps the posts within a radius of a point (`lat`, `lng`, `radius` in metres) and/or inside a box (`bounds`: a map's visible area); `'orderby' => 'distance'` puts the nearest first. Each post comes with its distance (`$post->distance`, `$query->meiliscout['distances']`). A geo query asks for Meilisearch on its own.
- A geo query Meilisearch does not answer (down, `geo_not_indexed`, `use_meilisearch => false`, an argument that is no area) returns no post, never every post; `$query->meiliscout['geo_unserved']` says why.

### Development

- The build tools pull patched versions of css-what, KaTeX, js-yaml, minimatch and smol-toml (npm advisories in the development dependencies; the plugin does not ship them).
- The JavaScript unit tests run again: `npm run test:js` uses Vitest 5, as `@wordpress/scripts` 37 expects, in jsdom like before.

## [3.2.3](https://github.com/Pollora/MeiliScout/releases/tag/3.2.3) - 2026-12-10

### Fixes

- The data class of the Query Monitor panel, `Pollora\MeiliScout\Integrations\QueryMonitor\Data`, has a file of its own: declared in `Collector.php`, it could not be autoloaded by its name before the collector was loaded.
- Importing a configuration brings the search weights its export carries; they were left out without a word.

### Development

- Unit coverage raised from 34 % to 94 % of the lines, with 92 % as the new floor; the tests no longer depend on the order they run in.
- Carbon 3.15.2 in the development dependencies (CVE-2026-141398, CVE-2026-140253); the plugin does not ship it.
- The GitHub actions of the workflows are pinned to a commit, and Dependabot keeps them up to date.

## [3.2.2](https://github.com/Pollora/MeiliScout/releases/tag/3.2.2) - 2026-12-08

### Fixes

- A post meta row without a key no longer stops the indexation.
- Terms ordered by `include` or `slug__in` follow the order of the array, whatever its keys.
- No fatal error when the indexing mode turns asynchronous in the middle of a request: the post is indexed at the end of it.
- The route check of the listings gives both addresses of a duplicated `Location` header.

### Development

- PHPStan at level 8, without baseline or ignored error.

## [3.2.1](https://github.com/Pollora/MeiliScout/releases/tag/3.2.1) - 2026-12-08

### Search fields with suggestions

- Diagnostics: an index source with a `filter` counts the documents its filter lets through, not the whole index, and says when none passes it.

## [3.2.0](https://github.com/Pollora/MeiliScout/releases/tag/3.2.0) - 2026-12-08

### Search fields with suggestions

- `'see_all' => false` removes a field's *See all results* link, for fields whose results page shows nothing more than the suggestions (a commune or a place to pick). On by default: fields keep the link.

## [3.1.0](https://github.com/Pollora/MeiliScout/releases/tag/3.1.0) - 2026-12-07

### Search fields with suggestions

- **Sources reading another plugin's index**: `'type' => 'index'` suggests the documents of an index declared through `meiliscout/indexables` (`index`, `title`, optional `url`, `filter`, `fields`). The browser still asks Meilisearch directly: the suggest key covers these indexes, and a field's token opens only the ones it reads, with its sources' filter. See [docs/AUTOSUGGEST.md](docs/AUTOSUGGEST.md#another-plugins-index).
- **A suggestion without an address completes the field**: choosing it puts its title in the field and submits the form, after `meiliscout-suggest:choose` (cancelable, with the suggestion and its document) on the input. A JavaScript template's link no longer gets an empty `href`.
- A field with its own `search_param` shows that parameter's value when its page opens; without it in the address, WordPress's search as before.
- `submit_text` (`meiliscout_get_suggest()`): a visible text for the submit button instead of the magnifier.
- Diagnostics: an index source's documents are counted, an empty index is reported, and a note says browsers read its documents whole.
- The suggest key searches another plugin's index only once a field reading it is printed, and keeps it while it is declared: sites whose fields read none keep their key (and the tokens of their cached pages).

## [3.0.0](https://github.com/Pollora/MeiliScout/releases/tag/3.0.0) - 2026-12-07

**Upgrading from 2.x:** move the site to PHP 8.3 or later first, then run `composer require pollora/meiliscout:^3.0`. Settings and indexes are kept. A site that extends MeiliScout's classes should read the two notes on types below.

### Changed

- **PHP 8.3 or later is required** (8.2 is no longer supported).
- Development: the repository follows the [Pollora harness](https://github.com/Pollora/harness).
- npm dependencies updated for their advisories; the built assets are unchanged.
- The `RuntimeException`s MeiliScout throws now have a class of their own, which extends it: catching `RuntimeException` works as before.
- **Class constants are typed.** A class that extends one of MeiliScout's and redeclares a constant must repeat its type.
- **Some methods now declare types** (`IndexCommand`, `Settings::save()`, `Application::boot()`, `ArrayQuery::set()`, the sitemap providers and the service providers' `register()`/`processIndexation()`). A class that extends one of them and overrides such a method must declare a compatible signature.

## [2.8.1](https://github.com/Pollora/MeiliScout/releases/tag/2.8.1) - 2026-12-07

### Fixed

- **Search weights now apply to `WP_Query` searches.** Since 2.6.0 they only ranked the suggestion fields and the admin preview: a site search ignored them, a field at 0 was still searched, and `$query->meiliscout['weighted']` was never set. Sites that saved weights will see their search results change.

## [2.8.0](https://github.com/Pollora/MeiliScout/releases/tag/2.8.0) - 2026-12-07

### MeiliScout moves to Pollora

- The repository is now [Pollora/MeiliScout](https://github.com/Pollora/MeiliScout) and the Composer package `pollora/meiliscout`, which replaces `amphibee/meiliscout`. Nothing else changes: plugin folder, namespace, settings, hooks and indexes are the same. Require `pollora/meiliscout:^2.8`; see [Installation](README.md#installation).
- A `LICENSE` file (MIT).

## [2.7.1](https://github.com/Pollora/MeiliScout/releases/tag/2.7.1) - 2026-12-07

### Security

- The release zip ships `symfony/http-client` 7.4.25 instead of 7.4.20, which had published security advisories. A site that installs the plugin with Composer chooses its own version: run `composer update symfony/http-client` there.
- Development dependencies updated for their advisories (Twig 3.31.1, `@wordpress/scripts` 37.3.0 and the npm lock). No high or critical npm advisory is left; the built assets are unchanged.

## [2.7.0](https://github.com/Pollora/MeiliScout/releases/tag/2.7.0) - 2026-12-07

### Embedders and hybrid search

- **Embedders declared in code**: `meiliscout_register_embedder($name, $config, $indexes = ['posts'])` and the `meiliscout/embedders` filter. Their settings go with the index settings whenever these are pushed (full indexation, real-time writes), so a full indexation no longer erases an embedder; an indexable's own `embedders` win. The API key is a callable or a constant / environment variable name, read when the settings are sent (left out when it cannot be read, a failing callable included): never stored in an option, left out of the settings' fingerprint (a new key pushes nothing) and of the configuration export (new `embedders` section: name, source, model, template; an import writes none). See [docs/EMBEDDERS.md](docs/EMBEDDERS.md).
- **Hybrid search from a `WP_Query`**: the `meiliscout_hybrid` query var (`embedder`, `semanticRatio`, `rankingScoreThreshold`) becomes Meilisearch's `hybrid` parameter; ignored without `s`. Ranking scores in `$query->meiliscout['ranking_scores']`, hits brought by meaning in `$query->meiliscout['semantic_hits']`. A hybrid search is not weighted.
- **Fallback by keywords**: an embedder error (`vector_embedding_error`, `invalid_search_embedder`, `invalid_search_hybrid_query`) or no answer in time runs the same search by keywords on Meilisearch, not on MySQL; `$query->meiliscout['hybrid_fallback']` says why, and the embedder is not asked again in the request; the count of a query paged by `offset` falls back the same way. Counted once per query as `hybrid_fallback`, apart from the MySQL fallbacks (`SearchFallbacks::lastDay()['hybrid']`).
- `wp meiliscout status` lists the embedders, the documents still without a vector, the failed tasks still to deal with (those after the index's last successful task) and the date of the last failure.
- The Indexation screen follows Meilisearch once a run has sent its documents (`GET /meiliscout/v1/indexation/backlog`): the site's tasks left and, while vectors are computed, the calls to the embedder; it says the indexation completed only once Meilisearch is done.
- `meiliscout/index_settings` filters the settings pushed to any index (`searchCutOffMs`...).
- Admin: **Content › Semantic search** lists the embedders of each index (source, model, documents with their vectors, failed tasks still to deal with, last failure; `GET /meiliscout/v1/content/embedders`, without API keys nor headers). The **Overview** shows the vectors of each index, lists other plugins' indexes (those of `meiliscout/indexables`), and counts the hybrid searches run by keywords.

### Dependencies

- `symfony/http-client` accepts `^6.4 || ^7.3 || ^8.0`, so the plugin installs next to projects locked on Symfony 6.4 or on 8.x. Tested with 8.2.0: unit tests and PHPStan pass, requests reach Meilisearch.

### Other plugins' indexes

- `meiliscout_sync_items($indexable, $items)` and `meiliscout_delete_items($indexable, $filter)` write and delete some documents of an indexable's index without a full indexation: the index is created with its settings when missing, documents go in batches, and with the asynchronous queue on they are sent by WP-Cron as posts are (the indexable must be in `meiliscout/indexables`).
- The activity log names these writes: "Documents written · index (n)", "Documents deleted · index: filter".
- `IndexNames::active()` reads another plugin's index under its prefixed name on a site indexed before 2.0 too: it used to return the unprefixed base name, where full indexations never write.

## [2.6.1](https://github.com/Pollora/MeiliScout/releases/tag/2.6.1) - 2026-11-05

### Indexing

- A selected taxonomy that is not registered on the request no longer empties the taxonomies index. A full indexation fetched every term in one `get_terms()` call, which WordPress refuses whole for one unknown taxonomy: a taxonomy registered only in the admin (Meta Box Views' `mb-views-category`, for instance) left the index without a single term under WP-CLI, and `get_terms()` back on MySQL. It is now left out, and `wp meiliscout index` names it in a `Warning:`; the count of terms to send and the recorded structure leave it out too, so its term queries stay on MySQL. The admin, where it is registered, asks for a reindex until one runs from there.

### Dependencies

- Build tooling updated (#78, #79, #81, #82): `@wordpress/scripts` 37.0.0 (`uuid` no longer needed), `@babel/core` 7.29.7, `markdown-it` 14.3.3, `fast-uri` 3.1.9. The built admin files are unchanged.

## [2.6.0](https://github.com/Pollora/MeiliScout/releases/tag/2.6.0) - 2026-10-20

### Search weights

- **Weights per field and per post type** (Content › Search weights, replacing *Relevance*): a switch and a 0–10 slider for the title, terms, excerpt, content and indexed custom fields, presets, and **Try a search**, which ranks real results with the weights on screen and says what ranked each. Real weights, made with Meilisearch's federated search (one query per weight tier, scaled by its weight, merged in one call; no duplicates); only a search by relevance is weighted, a field at 0 is left out of the hits and of their count, and a failing weighted search falls back to an ordinary one. Not set: every type keeps the defaults (title 4, terms 2, excerpt 1.5, content 1). Filter `meiliscout/search_weights`, `$query->meiliscout['weighted']`, `search_weights` in the configuration export. `POST /meiliscout/v1/content/weights/preview`. A [step-by-step guide](docs/WEIGHTS_GUIDE.md). See [docs/WEIGHTS.md](docs/WEIGHTS.md). The **suggestion fields** are weighted too: a posts source sends one search per weight in the same multi-search and the browser merges them (suggest plan version 2). Front listings are sorted by their own sorts, so weights do not rank them.

### Custom fields by name

- **ACF, Meta Box and WooCommerce fields are shown by their name** (“Project › Client sector”, “WooCommerce › Price”) with the meta key under it, instead of the raw key alone: in Content › Custom fields, in Relevance, and in the Listings screen. Nothing about indexing changes: a field is still indexed and used under its meta key.
- **Add a field** searches **by name or key**: the named fields come first, grouped by source (with chips to narrow to one), then the raw keys of the content. At most 20 are listed whatever the number of keys, and WordPress's own bookkeeping keys and ACF's `_field` references are not suggested.
- The **listing blocks** show field names too: the facet's *Filters on* and the sorts' *Field* (*Field: Project › Budget*), and a facet on a named field takes its short name as title in the editor, as on the front.
- The type shown is the one the declaring plugin knows (a flag stored as 0 and 1 is a yes / no), else guessed from the values.
- A listing facet on a named field is labelled with the field's short name when the definition gives no `label` (it was the facet's key).
- Declare names yourself with `meiliscout_register_meta_field()` or the `meiliscout/meta_fields` filter; support another plugin with a `FieldProvider` (`meiliscout/meta_field_providers`). See [docs/FIELDS.md](docs/FIELDS.md). ACF repeaters and flexible content are not offered yet.

## [2.5.1](https://github.com/Pollora/MeiliScout/releases/tag/2.5.1) - 2026-10-19

### Indexing

- A reindex asked from a `shutdown` callback, once the request's indexing queue already ran, is sent at the end of that `shutdown` instead of being lost. `meiliscout/reindex_post` fired after WooCommerce syncs a variable product (`shutdown`, priority 10), as MeiliFacets does when a variation changes, reaches the index again. A save made during the request is still sent first, at priority 0.

## [2.5.0](https://github.com/Pollora/MeiliScout/releases/tag/2.5.0) - 2026-10-15

**Run a full indexation after updating**: the posts index moves to format 6 (featured images). Until then everything works, without images in suggestions.

### Search fields with suggestions

- `meiliscout_register_suggest()` declares a field: its groups of suggestions (posts of some types, terms of some taxonomies) and options, validated with every error given. **A Meilisearch key of its own** (search only, posts and taxonomies indexes) signs the fields' tenant tokens, `GET /meiliscout/v1/suggest/{id}/token` renews one. The taxonomies index returns a term's own fields only while browsers search it (`meiliscout/term/displayed_attributes`). `meiliscout_suggest()` prints the field: a real search form that becomes an accessible combobox, asking Meilisearch directly (debounced, aborted, remembered), with a default suggestion (image, title with the match in bold, type), a full-screen sheet on a phone (visual viewport, back button, 3 suggestions per group) and recent searches kept in the browser. A source's `template` can be HTML, a Blade view, a Twig template, a theme part, a callable, a `SuggestTemplate` class or a JavaScript function (`js:<name>`); a `$hit` binder prints the bindings, and `fields` asks for more of the document. The **Search with suggestions** block, a *Suggestions* setting on the core Search block, and a `rest` transport (`GET /meiliscout/v1/suggest/{id}/search`) for a Meilisearch browsers cannot reach. A **Suggestions** screen (MeiliScout › Suggestions, once a field is declared: each field's checks, groups and what they read, the public URL and the key, which can be replaced) and `wp meiliscout check-suggest`. A [step-by-step guide](docs/AUTOSUGGEST_GUIDE.md). See [docs/AUTOSUGGEST.md](docs/AUTOSUGGEST.md).

### Indexing

- **Featured image in the posts index** (`thumbnail`: `url`, `width`, `height`, `alt`, or null): the `thumbnail` size by default, changed with `meiliscout/post/thumbnail_size`, or replaced per post with `meiliscout/post/thumbnail`. It is a public field, so browsers' cards can show it. Posts index **schema 6**: additive, queries keep reading a schema 5 index, but a full indexation is needed to fill the field (`wp meiliscout status` says so).

## [2.4.0](https://github.com/Pollora/MeiliScout/releases/tag/2.4.0) - 2026-10-15

### Admin

- **Setup assistant:** a full-screen, animated walk through the main settings, for a site that is not connected yet (it opens by itself until finished or dismissed; *Setup assistant* in the header opens it again). Seven steps: the checks of the site, the connection to Meilisearch (tested as you type, values set by the environment shown locked), what to index (post types, taxonomies, the most used custom fields, at most eight), when changes are sent and which queries Meilisearch serves, the front listings, the first indexation with its progress, and a summary. Each step saves as it is left. `GET`/`POST /meiliscout/v1/setup` hold its state.
- French typography: the French translations use non-breaking spaces before `: ; ! ?` and `%`, inside « », and between a number and its unit.

## [2.3.0](https://github.com/Pollora/MeiliScout/releases/tag/2.3.0) - 2026-10-14

### Configuration

- **Export and import the configuration** (Settings › Export / Import, `wp meiliscout export` and `import`): what is indexed, the fields searched, the queries served, the front listings' settings and the SEO rules in one versioned JSON file, to move from staging to production or from one site to the next. An import is read first and shows what it would change (values added and removed, warnings, whether the index must be rebuilt); `wp meiliscout import` is a dry run until `--apply`. The connection, the API keys, the listings key and the indexes' state never go in the file; the public URL of Meilisearch only on request. A plugin adds a section with `meiliscout/config_sections`. See [docs/CONFIGURATION.md](docs/CONFIGURATION.md#11-export-and-import-the-configuration).

### Documentation

- **Guides with screenshots:** [docs/LISTINGS_GUIDE.md](docs/LISTINGS_GUIDE.md) builds a listing step by step, in the block editor and in code (PHP, parts, Blade, Twig, cards); [docs/CONFIGURATION.md](docs/CONFIGURATION.md) goes from the connection to the first indexation, the queries served and the listings' settings, screen by screen. A new README, with a banner.
- The build tooling's lock file is updated (`npm audit fix`, no change to the built files).

## [2.2.0](https://github.com/Pollora/MeiliScout/releases/tag/2.2.0) - 2026-10-14

### Front listings

- **Classic themes** (Twenty Twenty-One checked): a listing carries `alignwide`, so the theme widens it past its reading column; the current page's number was invisible without a `primary` preset (the accent fell back on `currentColor`, read where it is used: now a registered color); *Show more* was centered.
- **Checkboxes of a list** are drawn by the kit (a framed box, the accent when ticked, a tick; `forced-colors` and reduced motion honoured) over the native input, which stays the control. Chips keep theirs. Checked on Twenty Twenty-Five (light, the Midnight variation) and Twenty Twenty-One.
- Date fields of a range stack when the column is narrow; the filters sheet is sized in `%`, not `vw` (a classic scrollbar made it overflow by its width).
- The current page's number was unreadable on themes that color links with some specificity (Twenty Twenty-Five): it was written in the color of its background.
- **UI kit:** the default look as documented tokens (the theme's presets, a site's `--meiliscout-color-*`, the admin's palette) resolved on the listing's elements, so a dark section of a theme gets a dark listing; chips (`'display' => 'chips'`), a panel (`<dialog>`) for the filters, buttons that take the theme's button style; a facet with no value to show is hidden; a specimen of every component at `/?meiliscout-ui-kit` (administrators, `WP_DEBUG`). Checked on Twenty Twenty-Five (light, a dark section), Twenty Twenty-One and at 375 px.
- Upgrading: the colors found in the theme's palette, or chosen in Settings › Listings, are no longer `--meiliscout-color-*` on `:root` but `--meiliscout-palette-*` on the listing's elements; a theme reading those variables outside a listing sets its own.
- A yes/no facet showed its title twice. Themes styling every button strongly (Twenty Twenty-One) turned *Show more* and the active filters into dark blocks.
- The search field lost the listing's search (`?q=…`): it was bound to a value the store did not have, with or without JavaScript.
- **Year facets:** `'source' => 'date'` (published) or `'date:modified'` lists the years of the posts' date with their counts, newest first, combined with `or`; `?<key>=2025,2024` in the URL; also in the *Facet* block (*Year of publication*). Written by the `date_query` builder, like WP_Query's `year`.
- **Date range facet:** `'source' => 'date', 'type' => 'range'` (also *A range of dates* in the *Facet* block): two date fields within what the posts have, `?period=2025-03-01..2025-06-30`, the last day included whole, chips in the site's date format. Written by the `date_query` builder; shared PHP/JS cases (`tests/fixtures/listings/date-cases.json`). The client's plan template is version 4: a page cached with the previous one reloads its listing as the server rendered it.
- **Toolbar above the results:** the total, the sort, the active-filter chips and the reset link sit over the results, in their column (`.meiliscout-listing__main`), not at the foot of the filters; *Apply* moved to the filters' panel. Upgrading: a stylesheet reading `.meiliscout-listing__filters .meiliscout-listing__toolbar` no longer matches.
- **Filters panel on small screens:** below 782 px a listing's search and facets go behind a *Filters (n)* button and open as a sheet, with *See N results* at its foot (the live count of `apply: button`, or closing the sheet when instant). Wider, nothing changes; without JavaScript the filters stay on the page. Listings placed part by part and the editor's blocks keep their filters in the page.
- **UI kit, finishing touches:** fields sized in `rem` (they followed a large theme font), a sort as wide as its longest choice, a magnifier in the search field, lighter active-filter chips on one line with the reset link, framed cards, the block's core pagination dressed like the kit's. A listing takes the theme's wide size instead of the reading column (`--meiliscout-max-width` to change it). The block's template groups the total and the sort on one line; listings already placed keep their blocks.

## [2.1.0](https://github.com/Pollora/MeiliScout/releases/tag/2.1.0) - 2026-10-12

### Front listings

- **A new module, off by default** (Settings › Listings, WordPress 6.9; #44 to #51): filterable listings of posts declared with `meiliscout_register_listing()` and printed with `meiliscout_listing()`. Facets on taxonomies (OR, AND, a term counted with its descendants) and meta keys (lists, ranges, booleans), sorts, a search, active filters, pagination; a `GET` form and real links without JavaScript, one canonical URL per state (301 to it). See [docs/LISTINGS.md](docs/LISTINGS.md).
- The browser counts the facets straight on Meilisearch, with a tenant token per listing signed by a key of their own (search only, posts index only), replaced from Settings › Listings. Results as an HTML fragment (default), as cards made in the browser from public fields (`transport => 'client'`), or by loading the page.
- **Developer mode:** the parts of a listing printed one by one, anywhere on the page (`meiliscout_listing_part()`, `meiliscout_facet()`, `meiliscout_active_filters()`, `meiliscout_listing_results()`, `meiliscout_pagination()`), Blade components (`<x-meiliscout::facet>`…) and Twig functions (Timber). Cards are part of the definition: a callable, a template part, a Blade view, a Twig template or a `CardRenderer`. DOM events `meiliscout:change` and `meiliscout:results`.
- **Editor mode:** the *Filterable listing* block holds the core's Post Template and pagination, *Facet* blocks and *Listing part* blocks (search, sort, total, active filters, apply, reset); its settings and errors in the editor, its definition saved with the post or template.
- **Default styles** that follow the theme (its fonts, its `theme.json` palette and spacing), colors set in Settings › Listings (automatic from the palette, a palette color or one of its own), off with a switch.
- While the module is on, the posts index returns public fields only: the ones a card shows, and the meta keys listings declare public (`meiliscout/post/displayed_attributes` keeps the last word). `meiliscout/hydrate_from_documents` is ignored while the index returns only some fields.
- **SEO:** a listing's page says what search engines may index (the listing, and facets of the path with one value each, two at most, enough results), with its canonical, adjacent pages and structured data (`ItemList`, `FAQPage`, breadcrumb), written through Yoast SEO, Rank Math, SEOPress, All in One SEO or WordPress alone; `noindex, follow` elsewhere, 404 past the last page. **SEO rules** give views a title, a description, a heading, an introduction and questions: MeiliScout › SEO rules, CSV import and export, `wp meiliscout seo-rules`.
- **Facets in the path** (`'path' => 'type'`: `/projects/type-refonte/`), without rewrite rules; 301 to the canonical form, 404 on a value that is no term. An OR facet's value shows what it adds to the selection (`+3`).
- **Languages:** Polylang and WPML. A listing's page, posts, counts and terms in each language, path prefixes per language, the language switcher and `hreflang` on indexable views, SEO rules copied to translations.
- **MeiliScout › Listings:** each declared listing, from PHP or a block, with its address in each language, facets, prefixes, parameters, its checks (indexed sources, a route without translation, a post hiding a view of a prefix, terms of several languages sharing a slug, reserved parameters, two listings on one page) and its counts compared with MySQL. `wp meiliscout check-listings` runs them, and asks each listing's URLs over HTTP (200, 301, 404, fragment); `wp meiliscout bench-listings` times a listing's page, fragment and counts.
- **Author facets** (`'source' => 'author'`): the posts' authors, by slug in the URL, counted on `post_author`; in the editor too.
- **A facet's search field** (`'search' => true`): typing narrows a long list's values, in the browser.
- **Sitemap:** the indexable views (each term of a facet of the path, the views of two facets an SEO rule names) in the sitemap of WordPress, Yoast SEO, Rank Math, SEOPress or All in One SEO, and at `/meiliscout-listings-sitemap.xml`.
- While the module runs, the posts index counts 1,000 values per facet instead of 100 (`meiliscout/post/max_values_per_facet`): a facet with more values offered only the first 100.
- **Accessibility:** after a page link, the focus goes to the results, named after their page (*Results, page 2 of 12*), scrolled into view; a value's link leaves the tab order once its box is the control.

### WP_Query

- **Posts schema 5:** each term of a hierarchical taxonomy carries the ids of its ancestors (`taxonomies.<taxonomy>.tree`, the term first). `tax_query` with `include_children` (`cat`, `category_name`, archives…) is one `IN` on the tree instead of the list of every descendant, and a facet on the tree counts a parent with its children. `AND` keeps the list WordPress builds. A term moved to another parent, or whose parent is deleted, re-indexes the posts of its subtree. (#41)
- The same search asked twice in a request reaches Meilisearch once (`meiliscout/search_memo`): a Query Loop's pagination blocks run its query again, 3 searches out of 4 on a paginated loop. Forgotten when a post or its terms change during the request. (#42)

### Indexing

- A full indexation without `--clear` removes the documents of posts and terms the database no longer has (deleted by an import, a restore, a direct SQL query), and of post types and taxonomies no longer indexed. They stayed searchable and counted. (#43)
- `wp meiliscout index --chunk-size` sent only the first post type: the chunk offset applied to each type. Every type is sent now, and `--clear --chunk-size` no longer leaves pages or custom types out of the index. (#43)
- `wp meiliscout index --chunk-size` failed on its first chunk when WP-CLI ran with `--path` or through a wrapper (`ddev wp`): each chunk now gets the run's global parameters. (#43)

### Upgrading

- The posts documents change (schema 5): until a full indexation rebuilds the posts index, queries list the descendants as before, and listings are served without counts.
- The front listings module stays off until it is turned on (Settings › Listings). Turned on, the posts index returns public fields only and counts 1,000 values per facet: a settings update of the index, no re-indexation. See [docs/LISTINGS.md](docs/LISTINGS.md).

## [2.0.0](https://github.com/Pollora/MeiliScout/releases/tag/2.0.0) - 2026-10-08

### Admin

- A new admin, one page with five screens: Overview, Content, Indexation, Search preview, Settings (#36). Order of the searched fields (Content › Relevance), MySQL fallbacks by reason, retry of a failed real-time task, real-time indexing off, detected type of each meta key, index size and freshness.

### Indexes

- Indexes are prefixed (`MEILI_INDEX_PREFIX`, or the site's domain), terms are grouped by taxonomy (`taxonomies.<taxonomy>.slug`; `terms.taxonomy` and `terms.slug` are no longer filterable), and a full indexation builds new indexes and switches searches over at the end (#35).

### WP_Query

- **Translate or fall back.** A query Meilisearch cannot answer as MySQL would now runs on MySQL, with the reason recorded, instead of returning other posts. About thirty arguments used to be ignored (`p`, `post__in`, `author`, `cat`, `year`, `offset`...): a category archive served by Meilisearch listed every post. See [docs/WP_QUERY.md](docs/WP_QUERY.md).
- Every `WP_Query` argument is translated but a few (`REGEXP`, `exact`, `perm`, `post_mime_type`, `title`...): posts by id, slug, parent and author, `date_query` and the date shortcuts, every `orderby` (`rand` and list orders in PHP), `meta_query` `LIKE` through Meilisearch's `CONTAINS` (Settings › Advanced), `sentence`, `search_columns`.
- Exact `found_posts` and `max_num_pages`, `fields` `ids` and `id=>parent` included; `posts_per_page => -1` up to Settings › Advanced › Maximum results per query (10,000, Meilisearch's default was 1,000).
- Posts are loaded from the database: the same objects MySQL gives (`meiliscout/hydrate_from_documents` to build them from the documents).
- A search with an explicit `orderby` follows it strictly (`sort` first in the ranking rules).
- Settings › Queries serves the site search, archives, REST searches and admin lists without `use_meilisearch` (all off by default).
- Content › Index private content (off by default): logged-in users get the private posts they may read.
- Debugging: `$query->meiliscout`, the `X-MeiliScout` header, a Query Monitor panel, Search preview › WP_Query arguments, fallbacks by reason on the overview, `wp meiliscout check-queries`.
- A plugin restricting posts through `posts_where`, `posts_clauses` and the other SQL filters sends the query to MySQL (`sql_filter:<hook>`), unless declared with `meiliscout/ignored_sql_filters`.
- `title`, `comment_status` and `ping_status` are translated (schema 4). Every value of a meta key is indexed, empty ones included; a comparison Meilisearch would make otherwise on a key's values (a negation over several values, serialized values, text in a numeric comparison) runs on MySQL.
- Media can be indexed (Content › Post types): attachments with their `inherit` status, their parent's status and their mime group; `post_mime_type`, `attachment`, `attachment_id` and the media library are served.
- A single post's query gets every status the index holds, as WordPress checks the status after the query.
- The integration suite checks that every `WP_Query` argument is translated or falls back with a case of its own.
- An indexable swapped in through `meiliscout/indexables` may narrow the index settings: queries read back what it pushed. A field the index does not return sends the query to MySQL (`undisplayed_attribute:<field>`), `search_columns` is checked against what the index searches, and a query without `LIMIT` stops at the lower of the two `maxTotalHits`.

### get_terms()

- `get_terms()` (`WP_Term_Query`) is served from the taxonomies index with `'use_meilisearch' => true`, or for the editor's term searches, REST term searches and admin term lists (Settings › Queries, off by default). Translate or fall back, as for posts: every argument, `child_of`, `pad_counts`, `hide_empty` on hierarchical taxonomies, `fields`, `object_ids` (through the posts index), metas, the plugins' SQL filters. See [docs/TERM_QUERY.md](docs/TERM_QUERY.md).
- Term meta keys are selected apart from the posts' (Content › Term fields); they used to take the posts' selection.
- Term counts are kept fresh, with their ancestors' tree counts; a full indexation no longer applies a chunk's offset to each taxonomy, nor creates the taxonomies index twice.
- `wp meiliscout check-queries --terms`, and a get_terms() mode in Search preview › Query arguments.

### Upgrading

The documents change (posts and terms: schema 4; each index now has its own version, so a later change to one index only rebuilds that one). Nothing breaks on update: queries that need the new fields run on MySQL until a full indexation rebuilds the indexes, which the admin asks for. See [docs/FILTERS.md](docs/FILTERS.md#upgrading-to-20).
