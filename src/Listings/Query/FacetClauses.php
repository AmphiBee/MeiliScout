<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Listings\Query;

use Pollora\MeiliScout\Listings\Definition\FacetDefinition;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Listings\State\UrlCodec;
use Pollora\MeiliScout\Query\Builders\DateQueryBuilder;
use Pollora\MeiliScout\Query\Builders\MetaQueryBuilder;
use Pollora\MeiliScout\Query\Builders\PostFieldsBuilder;
use Pollora\MeiliScout\Query\Builders\TaxQueryBuilder;
use Pollora\MeiliScout\Query\UnsupportedQuery;

/**
 * A facet's filters, written by MeiliScout's builders from WP_Query arguments
 * (one source of truth with WP_Query), then put together the same way here and
 * in the client: the values of an OR facet joined by OR, of an AND facet by
 * AND, a range's bounds by AND.
 *
 * The client gets the clause of every value it may offer and a template of a
 * range's bounds ({n}): it combines known clauses and never writes a filter.
 */
final class FacetClauses
{
    /**
     * Stands for a number in a range's bound templates.
     */
    private const int NUMBER = 987654321;

    /**
     * The WP_Query arguments of a facet's selection, empty when it has none.
     *
     * @return array{tax_query?: list<array<string, mixed>>, meta_query?: list<array<string, mixed>>, date_query?: list<array<int|string, mixed>>, author__in?: list<int>}
     */
    public static function args(FacetDefinition $facet, ListingState $state): array
    {
        if ($facet->type === FacetDefinition::RANGE) {
            $range = $state->rangeOf($facet->key);
            $clauses = [];

            if ($facet->isDateRange()) {
                $dates = array_filter(['after' => isset($range['min']) ? UrlCodec::number($facet, $range['min']) : null, 'before' => isset($range['max']) ? UrlCodec::number($facet, $range['max']) : null]);

                return $dates === [] ? [] : ['date_query' => [$dates + ['inclusive' => true, 'column' => $facet->name]]];
            }

            foreach (['min' => '>=', 'max' => '<='] as $bound => $compare) {
                if (isset($range[$bound])) {
                    $clauses[] = ['key' => $facet->name, 'value' => $range[$bound], 'compare' => $compare, 'type' => $facet->numericType()];
                }
            }

            return $clauses === [] ? [] : ['meta_query' => $clauses];
        }

        $values = $state->valuesOf($facet->key);

        if ($values === []) {
            return [];
        }

        if ($facet->isAuthor()) {
            return ['author__in' => array_map([self::class, 'authorId'], $values)];
        }

        if ($facet->isDate()) {
            return ['date_query' => [['relation' => 'OR', ...array_map(fn (string $year): array => self::yearClause($facet, $year), $values)]]];
        }

        if ($facet->type === FacetDefinition::BOOLEAN) {
            return ['meta_query' => [['key' => $facet->name, 'value' => $facet->booleanValue, 'compare' => '=']]];
        }

        if ($facet->isTaxonomy()) {
            $clause = fn (array $terms, string $operator): array => ['taxonomy' => $facet->name, 'field' => 'slug', 'terms' => $terms, 'operator' => $operator, 'include_children' => $facet->hierarchical];

            return ['tax_query' => $facet->logic === 'or'
                ? [$clause($values, 'IN')]
                : array_map(fn (string $value): array => $clause([$value], 'IN'), $values)];
        }

        return ['meta_query' => $facet->logic === 'or'
            ? [['key' => $facet->name, 'value' => $values, 'compare' => 'IN']]
            : array_map(fn (string $value): array => ['key' => $facet->name, 'value' => $value, 'compare' => '='], $values)];
    }

    /**
     * The filter of one value of a list or boolean facet: a term slug, a meta value, '1'.
     *
     * @throws UnsupportedQuery When the builders cannot translate it
     */
    public static function value(FacetDefinition $facet, string $value): string
    {
        if ($facet->isTaxonomy()) {
            return self::build(new TaxQueryBuilder, ['tax_query' => [
                ['taxonomy' => $facet->name, 'field' => 'slug', 'terms' => [$value], 'operator' => 'IN', 'include_children' => $facet->hierarchical],
            ]]);
        }

        if ($facet->isAuthor()) {
            return self::build(new PostFieldsBuilder, ['author__in' => [self::authorId($value)]]);
        }

        if ($facet->isDate()) {
            return self::build(new DateQueryBuilder, ['date_query' => [self::yearClause($facet, $value)]]);
        }

        $value = $facet->type === FacetDefinition::BOOLEAN ? $facet->booleanValue : $value;

        return self::build(new MetaQueryBuilder, ['meta_query' => [['key' => $facet->name, 'value' => $value, 'compare' => '=']]]);
    }

    /**
     * A range's bound filters, {n} standing for the number.
     *
     * @return array{min: string, max: string}
     *
     * @throws UnsupportedQuery
     */
    public static function bounds(FacetDefinition $facet): array
    {
        // A date range: the date builder's bounds of a day known, its timestamps standing for {n}
        // (the upper bound's is the day's last second: the client adds it, UrlCodec::clauseNumber())
        if ($facet->isDateRange()) {
            $template = fn (string $bound, string $stamp): string => str_replace($stamp, '{n}', self::build(new DateQueryBuilder, ['date_query' => [
                [$bound => '2000-01-01', 'inclusive' => true, 'column' => $facet->name],
            ]]));

            return ['min' => $template('after', '946684800'), 'max' => $template('before', '946771199')];
        }

        $template = fn (string $compare): string => str_replace((string) self::NUMBER, '{n}', self::build(new MetaQueryBuilder, ['meta_query' => [
            ['key' => $facet->name, 'value' => self::NUMBER, 'compare' => $compare, 'type' => $facet->numericType()],
        ]]));

        return ['min' => $template('>='), 'max' => $template('<=')];
    }

    /**
     * A facet's filter in a state, null when it has no selection.
     *
     * @param  array<string, string>|null  $known  Clauses already written, by value
     *
     * @throws UnsupportedQuery
     */
    public static function clause(FacetDefinition $facet, ListingState $state, ?array $known = null): ?string
    {
        if ($facet->type === FacetDefinition::RANGE) {
            $range = $state->rangeOf($facet->key);
            if ($range === []) {
                return null;
            }

            $bounds = self::bounds($facet);
            $parts = [];
            foreach (['min', 'max'] as $bound) {
                if (isset($range[$bound])) {
                    $parts[] = str_replace('{n}', UrlCodec::clauseNumber($facet, $bound, $range[$bound]), $bounds[$bound]);
                }
            }

            return count($parts) === 1 ? $parts[0] : '('.implode(' AND ', $parts).')';
        }

        $values = $state->valuesOf($facet->key);
        if ($values === []) {
            return null;
        }

        $clauses = array_map(fn (string $value) => $known[$value] ?? self::value($facet, $value), $values);

        return self::compose($facet, $clauses);
    }

    /**
     * @param  non-empty-list<string>  $clauses
     */
    public static function compose(FacetDefinition $facet, array $clauses): string
    {
        if (count($clauses) === 1) {
            return $clauses[0];
        }

        return $facet->logic === 'or' && $facet->type === FacetDefinition::LIST
            ? '('.implode(' OR ', $clauses).')'
            : '('.implode(' AND ', $clauses).')';
    }

    /**
     * A user's id from their slug (user_nicename, as author archives write it), 0 for none.
     */
    public static function authorId(string $slug): int
    {
        $user = get_user_by('slug', $slug);

        return $user instanceof \WP_User ? $user->ID : 0;
    }

    /**
     * A year of a date facet, as a date_query clause.
     *
     * @return array{year: int, column: string}
     */
    private static function yearClause(FacetDefinition $facet, string $year): array
    {
        return ['year' => (int) $year, 'column' => $facet->name];
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    private static function build(TaxQueryBuilder|MetaQueryBuilder|PostFieldsBuilder|DateQueryBuilder $builder, array $vars): string
    {
        $params = [];
        $builder->build(new ArrayQuery($vars), $params);

        return (string) ($params['filter'][0] ?? '');
    }
}
