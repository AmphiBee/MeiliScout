# Posts with a place

Store locators, "near you" blocks, a map listing what it shows: MeiliScout queries posts by where they are. Meilisearch filters them within a distance of a point or inside a box (a map's visible area), sorts them by distance, and gives each its distance, in a few milliseconds. Without Meilisearch, a geo query returns no post.

## Declaring where posts keep their place

```php
// functions.php, or a plugin: at any time before the query
meiliscout_register_geo('store', 'location');                                // one meta key holding both coordinates
meiliscout_register_geo('shop', ['lat' => 'latitude', 'lng' => 'longitude']); // or one key each
```

| Stored as | Example |
|---|---|
| ACF's *Google Map* field (and Secure Custom Fields) | `['address' => '…', 'lat' => '43.29', 'lng' => '5.57', 'zoom' => 14]` |
| Meta Box's *Map* field | `'43.29,5.57,14'` |
| Two keys | `latitude` = `43.29`, `longitude` = `5.57` |

The post type must be indexed (*Content › Post types*); the keys need not be. Each document gets `_geo` (`{lat, lng}`), and the posts index can filter and sort on it, **after the next full indexation**. A post without a valid place (empty, a latitude beyond ±90, a longitude beyond ±180) has no `_geo`: geo queries never return it.

The filter `meiliscout/geo_sources` receives the sources by post type (`GeoSource` instances) and may add or remove some.

## Querying

```php
// Within 50 km of Lyon, nearest first
$stores = new WP_Query([
    'post_type' => 'store',
    'meiliscout_geo' => ['lat' => 45.764, 'lng' => 4.8357, 'radius' => 50000], // metres
    'orderby' => 'distance',
]);

foreach ($stores->posts as $store) {
    printf('%s, %.1f km', $store->post_title, $store->distance / 1000);
}

// What a map shows: its visible area
new WP_Query([
    'post_type' => 'store',
    'meiliscout_geo' => ['bounds' => ['north' => 46.1, 'east' => 5.3, 'south' => 45.4, 'west' => 4.4]],
    'posts_per_page' => -1,
]);
```

| `meiliscout_geo` | |
|---|---|
| `lat`, `lng` | The point distances are measured from. Alone: every post with a place, to sort them by distance |
| `radius` | In metres, around the point |
| `bounds` | `north`, `east`, `south`, `west`, in degrees. A box across the antimeridian has its `west` east of its `east` |

`radius` and `bounds` together keep the posts in both. Any other argument of `WP_Query` works alongside, as without `meiliscout_geo`: types, taxonomies, custom fields, search, paging.

- **Only posts with a place** come back, from every post type the query asks for.
- **`'orderby' => 'distance'`** puts the nearest first, whatever `order` says (WordPress's default is `DESC`); `['distance' => 'DESC']` the farthest. Without `lat` and `lng` the query returns no post (`invalid_arg:meiliscout_geo`). It combines with other orders: `'distance title'`, `['distance' => 'ASC', 'date' => 'DESC']`.
- **Each post has its distance** from the point, in metres: `$post->distance`, and by post id in `$query->meiliscout['distances']` (for `'fields' => 'ids'` too). The post is a copy: WordPress's cached post never keeps the distance of a query. Meilisearch gives a hit's distance only with its place, so `_geo` is among the fields the index returns, browsers included once listings or suggest fields are on: a site that narrows `meiliscout/post/displayed_attributes` itself keeps `_geo` in its list.
- **A geo query asks for Meilisearch** on its own: no `use_meilisearch` needed.
- **An argument that is not an area** (a radius without a point, bounds with the south above the north, a latitude beyond 90, an order by distance without a point) returns **no post**, with `$query->meiliscout['geo_unserved'] = 'invalid_arg:meiliscout_geo'`: MySQL would ignore it and return every post.

## When Meilisearch does not answer

MySQL knows no distance: left to it, a geo query would return every post. So a geo query Meilisearch does not answer returns **no post** (`found_posts` 0), and `$query->meiliscout['geo_unserved']` says why: `unreachable`, `engine_error`, `geo_not_indexed` (no full indexation since the declaration), `invalid_arg:meiliscout_geo`, or `not_served` (the query has `'use_meilisearch' => false`, or the `meiliscout/skip_query_integration` filter kept it on MySQL).

There is no answer from the database: a page that must show something while Meilisearch is down shows its own fallback content, for instance when `$query->meiliscout['geo_unserved']` is set.

## What is left to the theme

The map itself (Leaflet, Google Maps...), the visitor's position (the browser's, or one guessed from their address), and the listings: their facets and sorts do not offer distance yet.
