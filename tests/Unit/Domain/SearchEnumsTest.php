<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Domain;

use Pollora\MeiliScout\Domain\Search\Enums\ComparisonOperator;
use Pollora\MeiliScout\Domain\Search\Enums\MetaType;
use Pollora\MeiliScout\Domain\Search\Enums\TaxonomyFields;
use Pollora\MeiliScout\Domain\Search\Validators\EnumValidator;
use Pollora\MeiliScout\Query\Builders\DateQueryBuilder;
use Pollora\MeiliScout\Query\Builders\MetaQueryBuilder;

/** @return list<string> */
function operatorValues(array $operators): array
{
    $values = array_map(fn (ComparisonOperator $operator) => $operator->value, $operators);
    sort($values);

    return $values;
}

it('lists the meta operators the meta query builder knows', function () {
    $known = array_keys((new \ReflectionClassConstant(MetaQueryBuilder::class, 'OPERATORS'))->getValue());
    sort($known);

    expect(operatorValues(ComparisonOperator::getMetaOperators()))->toBe($known);
});

it('lists the date compares the date query builder knows', function () {
    $known = (new \ReflectionClassConstant(DateQueryBuilder::class, 'COMPARES'))->getValue();
    sort($known);

    expect(operatorValues(ComparisonOperator::getDateOperators()))->toBe($known);
});

it('lists the operators of a taxonomy clause', function () {
    expect(operatorValues(ComparisonOperator::getTaxonomyOperators()))->toBe(['AND', 'EXISTS', 'IN', 'NOT EXISTS', 'NOT IN']);
});

it('defaults as WordPress does', function () {
    expect(ComparisonOperator::getDefault())->toBe(ComparisonOperator::EQUALS)
        ->and(ComparisonOperator::getTaxonomyDefault())->toBe(ComparisonOperator::IN)
        ->and(MetaType::getDefault())->toBe(MetaType::CHAR)
        ->and(TaxonomyFields::getDefault())->toBe(TaxonomyFields::TERM_ID)
        ->and(TaxonomyFields::values())->toBe(['term_id', 'slug', 'name', 'term_taxonomy_id']);
});

it('keeps a value of the enumeration, and gives the default for any other', function (string $value, bool $valid, TaxonomyFields $kept) {
    expect(EnumValidator::isValid(TaxonomyFields::class, $value))->toBe($valid)
        ->and(EnumValidator::getValidValueOrDefault(TaxonomyFields::class, $value, TaxonomyFields::TERM_ID))->toBe($kept);
})->with([
    ['slug', true, TaxonomyFields::SLUG],
    ['SLUG', false, TaxonomyFields::TERM_ID],
]);
