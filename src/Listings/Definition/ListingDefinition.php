<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Listings\Definition;

use Pollora\MeiliScout\Config\Settings;
use Pollora\MeiliScout\Fields\FieldRegistry;
use Pollora\MeiliScout\Fields\MetaField;
use Pollora\MeiliScout\Listings\Render\Cards;
use Pollora\MeiliScout\Listings\State\ReservedParameters;

/**
 * A listing: the posts it shows, its facets, sorts and transport. Declared in
 * PHP (meiliscout_register_listing()) or by a block; both give this structure.
 *
 * Validated once: a definition that names an unindexed post type or meta key,
 * a reserved parameter, or an unknown option is refused with every reason.
 */
final class ListingDefinition
{
    public const array TRANSPORTS = ['fragment', 'client', 'page'];

    /**
     * WP_Query orderby values a sort may use (the ones Meilisearch can sort on).
     */
    private const array ORDERBY = ['date', 'modified', 'title', 'menu_order', 'comment_count', 'ID', 'meta_value', 'meta_value_num'];

    /**
     * @param  list<string>  $postTypes
     * @param  array{tax_query?: array<int|string, mixed>, meta_query?: array<int|string, mixed>}  $base
     * @param  array<string, array{label: string, orderby: string, order: string, meta_key?: string}>  $sorts
     * @param  list<FacetDefinition>  $facets
     * @param  list<string>  $publicMetas
     * @param  array{page?: int, post?: int, archive?: string}  $route
     */
    private function __construct(
        public readonly string $id,
        public readonly array $postTypes,
        public readonly array $base,
        public readonly int $perPage,
        public readonly array $sorts,
        public readonly string $defaultSort,
        public readonly string $transport,
        public readonly bool $personalised,
        public readonly string $apply,
        public readonly array $facets,
        public readonly array $publicMetas,
        public readonly array $route,
        public readonly string $sortParam,
        public readonly string $searchParam,
        public readonly mixed $card = null,
        public readonly ?string $clientCard = null,
        public readonly bool $seo = true,
        public readonly int $seoMaxDepth = 2,
        public readonly int $seoMinResults = 3,
    ) {}

    /**
     * Its facets in the URL's path, in the definition's order.
     *
     * @return list<FacetDefinition>
     */
    public function pathFacets(): array
    {
        return array_values(array_filter($this->facets, fn (FacetDefinition $facet): bool => $facet->inPath()));
    }

    /**
     * @param  array<string, mixed>  $args
     *
     * @throws InvalidListing
     */
    public static function fromArray(string $id, array $args): self
    {
        $errors = [];

        if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
            $errors[] = 'The id may only hold lowercase letters, digits, - and _.';
        }

        $indexedTypes = (array) Settings::get('indexed_post_types', []);
        $postTypes = array_values(array_map(strval(...), (array) ($args['post_types'] ?? [])));

        if ($postTypes === []) {
            $errors[] = 'post_types is required.';
        }

        foreach (array_diff($postTypes, $indexedTypes) as $type) {
            $errors[] = sprintf('The post type "%s" is not indexed (Content › Post types).', $type);
        }

        $base = [];
        foreach (['tax_query', 'meta_query'] as $clause) {
            if (isset($args['base'][$clause])) {
                if (! is_array($args['base'][$clause])) {
                    $errors[] = "base.{$clause} must be an array.";
                } else {
                    $base[$clause] = $args['base'][$clause];
                }
            }
        }

        $transport = (string) ($args['transport'] ?? 'fragment');
        if (! in_array($transport, self::TRANSPORTS, true)) {
            $errors[] = sprintf('transport must be one of %s.', implode(', ', self::TRANSPORTS));
        }

        $apply = (string) ($args['apply'] ?? 'instant');
        if (! in_array($apply, ['instant', 'button'], true)) {
            $errors[] = 'apply must be instant or button.';
        }

        $sortParam = (string) ($args['sort_param'] ?? 'sort');
        $searchParam = (string) ($args['search_param'] ?? 'q');

        $sorts = self::sorts($args['sorts'] ?? null, $errors);
        $defaultSort = (string) ($args['default_sort'] ?? array_key_first($sorts));
        if (! isset($sorts[$defaultSort])) {
            $errors[] = sprintf('default_sort "%s" is not one of the sorts.', $defaultSort);
        }

        $indexedMetas = (array) Settings::get('indexed_meta_keys', []);
        $facets = [];
        $params = [$sortParam, $searchParam];

        foreach ((array) ($args['facets'] ?? []) as $key => $facet) {
            $built = self::buildFacet((string) $key, is_array($facet) ? $facet : [], $indexedMetas, $errors);

            if (! $built instanceof FacetDefinition) {
                continue;
            }

            if (in_array($built->param, $params, true)) {
                $errors[] = sprintf('The parameter "%s" is used twice.', $built->param);
            }
            $params[] = $built->param;
            $facets[] = $built;
        }

        foreach ($params as $param) {
            if (ReservedParameters::isReserved($param)) {
                $errors[] = sprintf('The parameter "%s" is reserved (WordPress, WooCommerce or page caches read it).', $param);
            }
        }

        $publicMetas = array_values(array_map(strval(...), (array) ($args['public_metas'] ?? [])));
        foreach (array_diff($publicMetas, $indexedMetas) as $key) {
            $errors[] = sprintf('The public meta key "%s" is not indexed.', $key);
        }

        $card = $args['card'] ?? null;
        if (! Cards::isValid($card)) {
            $errors[] = 'card must be a callable, a template part name, blade:<view>, twig:<template> or a CardRenderer.';
        }

        $clientCard = $args['client_card'] ?? null;
        if ($clientCard !== null && (! is_string($clientCard) || $clientCard === '')) {
            $errors[] = 'client_card must be the markup of a card, bound to context.hit.';
        }

        // Facets in the path: taxonomy lists, prefixes no other prefix starts, on a route
        $prefixes = [];
        foreach ($facets as $facet) {
            if (! $facet->inPath()) {
                continue;
            }
            if (! $facet->isTaxonomy() || $facet->type !== FacetDefinition::LIST) {
                $errors[] = sprintf('The facet "%s": only a taxonomy list may go in the path.', $facet->key);
            }
            foreach ($facet->prefixes() as $mine) {
                if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $mine)) {
                    $errors[] = sprintf('The facet "%s": its path prefix may only hold lowercase letters, digits and single dashes.', $facet->key);
                }
                // Every language's prefixes are read in every language (the language is not known yet)
                foreach ($prefixes as $other => $theirs) {
                    foreach ($theirs as $prefix) {
                        if ($prefix === $mine || str_starts_with($prefix.'-', $mine.'-') || str_starts_with($mine.'-', $prefix.'-')) {
                            $errors[] = sprintf('The path prefixes of "%s" and "%s" cannot be told apart.', $other, $facet->key);
                        }
                    }
                }
            }
            $prefixes[$facet->key] = $facet->prefixes();
        }

        $seo = $args['seo'] ?? true;
        $seoMaxDepth = is_array($seo) ? max(0, (int) ($seo['max_depth'] ?? 2)) : 2;
        $seoMinResults = is_array($seo) ? max(1, (int) ($seo['min_results'] ?? 3)) : 3;

        $route = [];
        if (isset($args['route']['page'])) {
            $route['page'] = (int) $args['route']['page'];
        } elseif (isset($args['route']['post'])) {
            $route['post'] = (int) $args['route']['post'];
        } elseif (isset($args['route']['archive'])) {
            $route['archive'] = (string) $args['route']['archive'];
        }

        if ($prefixes !== [] && $route === []) {
            $errors[] = 'Facets in the path need a route: the page their segments follow.';
        }

        if ($errors !== []) {
            throw new InvalidListing($id, $errors);
        }

        return new self(
            $id,
            $postTypes,
            $base,
            max(1, (int) ($args['per_page'] ?? 12)),
            $sorts,
            $defaultSort,
            $transport,
            (bool) ($args['personalised'] ?? false),
            $apply,
            $facets,
            $publicMetas,
            $route,
            $sortParam,
            $searchParam,
            $card,
            $clientCard,
            $seo !== false,
            $seoMaxDepth,
            $seoMinResults,
        );
    }

    public function facet(string $key): ?FacetDefinition
    {
        foreach ($this->facets as $facet) {
            if ($facet->key === $key) {
                return $facet;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $errors
     * @return array<string, array{label: string, orderby: string, order: string, meta_key?: string}>
     */
    private static function sorts(mixed $sorts, array &$errors): array
    {
        if (! is_array($sorts) || $sorts === []) {
            return ['date' => ['label' => __('Newest first', 'meiliscout'), 'orderby' => 'date', 'order' => 'DESC']];
        }

        $valid = [];

        foreach ($sorts as $key => $sort) {
            $orderby = (string) ($sort['orderby'] ?? '');
            $order = strtoupper((string) ($sort['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

            if (! in_array($orderby, self::ORDERBY, true)) {
                $errors[] = sprintf('The sort "%s" orders by "%s", which listings cannot sort on.', $key, $orderby);

                continue;
            }

            if (str_starts_with($orderby, 'meta_value') && empty($sort['meta_key'])) {
                $errors[] = sprintf('The sort "%s" needs a meta_key.', $key);

                continue;
            }

            $valid[(string) $key] = array_filter([
                'label' => (string) ($sort['label'] ?? $key),
                'orderby' => $orderby,
                'order' => $order,
                'meta_key' => isset($sort['meta_key']) ? (string) $sort['meta_key'] : null,
            ], fn (?string $value): bool => $value !== null);
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<mixed>  $indexedMetas
     * @param  list<string>  $errors
     */
    private static function buildFacet(string $key, array $args, array $indexedMetas, array &$errors): ?FacetDefinition
    {
        if (! preg_match('/^[a-z0-9_]+$/', $key)) {
            $errors[] = sprintf('The facet key "%s" may only hold lowercase letters, digits and _.', $key);

            return null;
        }

        $rawSource = (string) ($args['source'] ?? '');
        [$source, $name] = match (true) {
            $rawSource === 'author' => ['author', 'author'],
            // date: the post's date, date:modified: its last modification
            $rawSource === 'date' || $rawSource === 'date:published' => ['date', 'post_date'],
            $rawSource === 'date:modified' => ['date', 'post_modified'],
            default => array_pad(explode(':', $rawSource, 2), 2, ''),
        };
        $type = (string) ($args['type'] ?? FacetDefinition::LIST);
        $logic = (string) ($args['logic'] ?? 'or');

        if (! in_array($source, ['taxonomy', 'meta', 'author', 'date'], true) || $name === '') {
            $errors[] = sprintf('The facet "%s" needs a source: taxonomy:<name>, meta:<key>, author or date.', $key);

            return null;
        }

        if ($source === 'taxonomy' && ! taxonomy_exists($name)) {
            $errors[] = sprintf('The facet "%s" reads the taxonomy "%s", which does not exist.', $key, $name);

            return null;
        }

        if ($source === 'meta' && ! in_array($name, $indexedMetas, true)) {
            $errors[] = sprintf('The facet "%s" reads the meta key "%s", which is not indexed (Content › Meta keys).', $key, $name);

            return null;
        }

        if (! in_array($type, [FacetDefinition::LIST, FacetDefinition::RANGE, FacetDefinition::BOOLEAN], true)) {
            $errors[] = sprintf('The facet "%s" has an unknown type "%s".', $key, $type);

            return null;
        }

        if (($type === FacetDefinition::BOOLEAN && $source !== 'meta') || ($type === FacetDefinition::RANGE && ! in_array($source, ['meta', 'date'], true))) {
            $errors[] = sprintf('The facet "%s": ranges and booleans read a meta key (a range may also read the date).', $key);

            return null;
        }

        if (! in_array($logic, ['or', 'and'], true)) {
            $errors[] = sprintf('The facet "%s": logic must be or or and.', $key);

            return null;
        }

        $display = (string) ($args['display'] ?? 'list');
        if (! in_array($display, ['list', 'chips'], true)) {
            $errors[] = sprintf('The facet "%s": display must be list or chips.', $key);

            return null;
        }

        if ($display === 'chips' && $type === FacetDefinition::RANGE) {
            $errors[] = sprintf('The facet "%s": a range has no values to show as chips.', $key);

            return null;
        }

        if (! empty($args['search']) && $type !== FacetDefinition::LIST) {
            $errors[] = sprintf('The facet "%s": only a list has values to search.', $key);

            return null;
        }

        // A post has one author: all of two authors is no post
        if ($source === 'author' && $logic === 'and') {
            $errors[] = sprintf('The facet "%s": a post has one author, its values combine with or.', $key);

            return null;
        }

        // ... and one year
        if ($source === 'date' && $logic === 'and') {
            $errors[] = sprintf('The facet "%s": a post has one date, its years combine with or.', $key);

            return null;
        }

        $taxonomy = $source === 'taxonomy' ? get_taxonomy($name) : null;
        $label = (string) ($args['label'] ?? match (true) {
            (bool) $taxonomy => $taxonomy->labels->singular_name,
            $source === 'author' => __('Author', 'meiliscout'),
            $source === 'date' && $type === FacetDefinition::RANGE => $name === 'post_modified' ? __('Date modified', 'meiliscout') : __('Date', 'meiliscout'),
            $source === 'date' => $name === 'post_modified' ? __('Year modified', 'meiliscout') : __('Year', 'meiliscout'),
            // A custom field a plugin named ("Budget"), rather than the facet's key
            $source === 'meta' && FieldRegistry::get($name) instanceof MetaField => FieldRegistry::get($name)->shortLabel(),
            default => $key,
        });

        // WordPress reads author: an author facet keyed so is named after its title (auteur), as blocks are
        $param = (string) ($args['param'] ?? $key);
        if (! isset($args['param']) && $source === 'author' && ReservedParameters::isReserved($param)) {
            $title = sanitize_title($label);
            $param = $title !== '' && ! ReservedParameters::isReserved($title) ? $title : $key.'_';
        }
        $hierarchical = $taxonomy !== null && $taxonomy !== false && $taxonomy->hierarchical && ($args['hierarchy'] ?? 'tree') !== 'flat';

        return new FacetDefinition(
            key: $key,
            source: $source,
            name: $name,
            type: $type,
            logic: $logic,
            hierarchical: $hierarchical,
            param: $param,
            label: $label,
            labels: array_map(strval(...), (array) ($args['labels'] ?? [])),
            limit: max(0, (int) ($args['limit'] ?? 0)),
            decimals: max(0, min(6, (int) ($args['decimals'] ?? 0))),
            booleanValue: (string) ($args['value'] ?? '1'),
            // true: the facet's parameter name; by language: the first is the default
            path: match (true) {
                ! isset($args['path']) || $args['path'] === false => null,
                $args['path'] === true => $param,
                is_array($args['path']) => (string) (reset($args['path']) ?: ''),
                default => (string) $args['path'],
            },
            paths: is_array($args['path'] ?? null) ? array_map(strval(...), $args['path']) : [],
            search: (bool) ($args['search'] ?? false),
            display: $display,
        );
    }
}
