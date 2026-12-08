<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Render;

use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Suggest\Definition\SuggestDefinition;
use Pollora\MeiliScout\Suggest\Render\Plan;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

require_once dirname(__DIR__, 2).'/Listings/Render/support.php';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

function planDefinition(array $args = []): SuggestDefinition
{
    return SuggestDefinition::fromArray('search', $args + ['sources' => [
        'posts' => ['post_types' => ['post', 'page'], 'limit' => 4, 'label' => 'Content'],
        'terms' => ['type' => 'terms', 'taxonomies' => ['category']],
    ]]);
}

it('writes one search per source, on its index, filtered to what it shows', function () {
    $plan = Plan::forDefinition(planDefinition(['public_metas' => ['price']]));

    expect($plan['version'])->toBe(Plan::VERSION)
        ->and($plan['sources'][0])->toBe([
            'key' => 'posts',
            'type' => 'posts',
            'label' => 'Content',
            'limit' => 4,
            'search' => [
                'indexUid' => IndexNames::active('posts'),
                'filter' => 'post_type IN ["post", "page"]',
                'limit' => 4,
                'attributesToRetrieve' => ['ID', 'post_title', 'url', 'post_type', 'thumbnail', 'metas.price'],
                'attributesToHighlight' => ['post_title'],
            ],
        ])
        ->and($plan['sources'][1]['search'])->toBe([
            'indexUid' => IndexNames::active('taxonomies'),
            'filter' => 'taxonomy IN ["category"]',
            'limit' => 3,
            // The posts' public metas are not the terms'
            'attributesToRetrieve' => ['term_id', 'name', 'url', 'taxonomy', 'count'],
            'attributesToHighlight' => ['name'],
        ]);
});

it('splits a source of posts into one search per weight, within its filter', function () {
    $GLOBALS['wp_options']['meiliscout/search_weights'] = ['post' => ['post_title' => 5, 'content_text' => 1], 'page' => ['post_title' => 5]];

    $plan = Plan::forDefinition(planDefinition());
    $searches = $plan['sources'][0]['searches'];

    expect(array_column($searches, 'weight'))->toBe([5.0, 1.0])
        ->and($searches[0]['search']['filter'])->toBe('(post_type IN ["post", "page"]) AND post_type IN ["post", "page"]')
        ->and($searches[1]['search']['filter'])->toBe('(post_type IN ["post", "page"]) AND post_type IN ["post"]')
        ->and($searches[0]['search']['attributesToSearchOn'])->toBe(['post_title'])
        ->and($searches[1]['search']['attributesToSearchOn'])->toBe(['content_text'])
        ->and($searches[0]['search']['showRankingScore'])->toBeTrue()
        ->and($searches[0]['search']['indexUid'])->toBe(IndexNames::active('posts'))
        ->and($plan['sources'][1])->not->toHaveKey('searches')
        ->and(Plan::searches($plan['sources'][0]))->toBe(array_column($searches, 'search'))
        ->and(Plan::searches($plan['sources'][1]))->toBe([$plan['sources'][1]['search']]);
});

it('keeps one search when every weight is the same', function () {
    $GLOBALS['wp_options']['meiliscout/search_weights'] = ['post' => ['post_title' => 2], 'page' => ['post_title' => 2]];

    expect(Plan::forDefinition(planDefinition())['sources'][0])->not->toHaveKey('searches');
});

it('names each post type and taxonomy, by its own name when it has none', function () {
    wpStub('get_post_type_object', fn (string $type) => $type === 'post' ? (object) ['labels' => (object) ['singular_name' => 'Article']] : null);

    expect(Plan::labels(planDefinition()))->toBe(['post' => 'Article', 'page' => 'page', 'category' => 'Category']);
});
