<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms;

use Pollora\MeiliScout\Query\Terms\ObjectTerms;
use Pollora\MeiliScout\Query\UnsupportedQuery;
use Pollora\MeiliScout\Services\IndexSettings;

require_once __DIR__.'/termFixtures.php';

beforeEach(function () {
    $this->wpdb = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wp_options'] = ['meiliscout/indexed_post_types' => ['post']];
    $GLOBALS['wpdb'] = termDatabase([postRow(1), postRow(2)]);
    wpStub('get_taxonomy', fn () => postTaxonomy('post'));
    wpStub('is_object_in_taxonomy', true);
});
afterEach(function () {
    $GLOBALS['wpdb'] = $this->wpdb;
    $GLOBALS['wp_options'] = [];
});

it('reads the terms of the posts in the queried taxonomies from the posts index', function () {
    $client = termClient($this, [[
        ['ID' => '1', 'taxonomies' => ['category' => [['term_id' => '5'], ['term_id' => 6]], 'post_tag' => [['term_id' => 5]], 'genre' => [['term_id' => 99]]]],
        ['ID' => 2],
    ]], $searches);

    expect((new ObjectTerms($client))->of([1, 2, 2, 0, -3], ['category', 'post_tag']))->toBe([1 => [5, 6], 2 => []])
        ->and($GLOBALS['wpdb']->prepared[0][1])->toBe([1, 2])
        ->and($GLOBALS['wpdb']->prepared[0][0])->toContain('IN (%d,%d)')
        ->and($searches[0]['params'])->toBe(['filter' => 'ID IN [1, 2]', 'limit' => 2, 'attributesToRetrieve' => ['ID', 'taxonomies']])
        ->and($searches[0]['index'])->toEndWith('posts');
});

it('asks nothing when no object is a post', function (array $ids, array $rows) {
    $GLOBALS['wpdb'] = termDatabase($rows);
    $client = termClient($this, [], $searches);

    expect((new ObjectTerms($client))->of($ids, ['category']))->toBe([])
        ->and($searches)->toBe([]);
})->with([
    'no id' => [[0], []],
    'ids that are no posts' => [[7], []],
]);

it('falls back for a post the index lacks', function (object $row, bool $inTaxonomy) {
    $GLOBALS['wpdb'] = termDatabase([$row]);
    wpStub('is_object_in_taxonomy', $inTaxonomy);

    expect(fn () => (new ObjectTerms(termClient($this, [])))->of([3], ['category']))
        ->toThrow(UnsupportedQuery::class, 'unindexed_object:3');
})->with([
    'a type not indexed' => [postRow(3, 'page'), true],
    'a status not served' => [postRow(3, 'post', 'draft'), true],
    'a type without the taxonomy' => [postRow(3), false],
]);

it('falls back for taxonomies it cannot read from post documents', function (array $taxonomies, mixed $taxonomy, string $reason) {
    wpStub('get_taxonomy', $taxonomy);
    wpStub('post_type_exists', fn (string $type) => $type === 'post');

    expect(fn () => (new ObjectTerms(termClient($this, [])))->of([1], $taxonomies))->toThrow(UnsupportedQuery::class, $reason);
})->with([
    'none named' => [[], null, 'unindexed_object:any_taxonomy'],
    'unknown' => [['nope'], false, 'unindexed_object:nope'],
    'of users too' => [['team'], fn () => postTaxonomy('post', 'user'), 'unindexed_object:team'],
]);

it('falls back on a posts index too old to group terms', function () {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = ['posts' => 2];

    expect(fn () => (new ObjectTerms(termClient($this, [])))->of([1], ['category']))->toThrow(UnsupportedQuery::class, 'schema_too_old');
});

it('falls back when the index does not return the attributes it reads', function () {
    $GLOBALS['wp_options']['meiliscout/schema_version'] = ['posts' => 6];
    $GLOBALS['wp_options']['meiliscout/active_indexes'] = ['posts' => 'site_posts'];
    $prefix = (new \ReflectionClassConstant(IndexSettings::class, 'ATTRIBUTES_OPTION_PREFIX'))->getValue();
    $GLOBALS['wp_options'][$prefix.'site_posts'] = ['displayedAttributes' => ['ID']];

    expect(fn () => (new ObjectTerms(termClient($this, [])))->of([1], ['category']))
        ->toThrow(UnsupportedQuery::class, 'undisplayed_attribute:taxonomies');
});
