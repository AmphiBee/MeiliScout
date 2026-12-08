<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Fields;

use Pollora\MeiliScout\Fields\MetaField;

it('gives the name alone, without where it sits', function (string $label, string $short) {
    expect((new MetaField('budget', $label, 'Studio', 'custom'))->shortLabel())->toBe($short);
})->with([
    'a path' => ['Project › Budget', 'Budget'],
    'a name' => ['Budget', 'Budget'],
    'a path ending in nothing' => ['Project › ', 'Project › '],
]);

it('applies to its own post types, or to any when it names none', function (array $own, array $asked, bool $applies) {
    expect((new MetaField('budget', 'Budget', '', 'custom', postTypes: $own))->appliesTo($asked))->toBe($applies);
})->with([
    'shared' => [['film'], ['post', 'film'], true],
    'none shared' => [['film'], ['post'], false],
    'any field' => [[], ['post'], true],
    'any type' => [['film'], [], true],
]);

it('describes itself without its companion keys', function () {
    $field = new MetaField('budget', 'Budget', 'Studio', 'acf', 'number', ['film'], ['_budget']);

    expect($field->toArray())->toBe(['key' => 'budget', 'label' => 'Budget', 'group' => 'Studio', 'source' => 'acf', 'type' => 'number', 'post_types' => ['film']]);
});
