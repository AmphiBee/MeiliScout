<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Config\Portability;

use Pollora\MeiliScout\Config\Portability\SectionPlan;
use Pollora\MeiliScout\Config\Portability\Transfer;
use Pollora\MeiliScout\Config\Settings;
use Pollora\MeiliScout\Search\SearchWeights;

beforeEach(function () {
    $GLOBALS['wp_options'] = [];
    $GLOBALS['portability_post_types'] = ['post', 'page'];
    putenv('MEILISCOUT_ASYNC_INDEXING');
});

afterEach(function () {
    $GLOBALS['wp_options'] = [];
    unset($GLOBALS['portability_post_types']);
});

/**
 * @param  array<string, mixed>  $indexing
 */
function importIndexing(array $indexing): array
{
    $plan = Transfer::plan(['meiliscout_export' => 1, 'sections' => ['indexing' => $indexing]]);

    return [$plan, $plan->sections['indexing']];
}

it('writes the search weights a file carries, as another site exported them', function () {
    Settings::save('indexed_post_types', ['post']);
    Settings::save(SearchWeights::SETTING, ['post' => ['post_title' => 7.0, 'content_text' => 2.5]]);
    $file = json_encode(Transfer::export(['indexing']));
    unset($GLOBALS['wp_options']['meiliscout/'.SearchWeights::SETTING]);

    $plan = Transfer::plan(Transfer::parse((string) $file));

    expect($plan->changes())->toBeTrue()
        ->and($plan->reindex())->toBeTrue()
        ->and(Transfer::apply($plan))->toBe(['indexing'])
        ->and(SearchWeights::configured())->toBe(['post' => ['post_title' => 7.0, 'content_text' => 2.5]]);
});

it('shows the weights before and after, one line per type', function () {
    Settings::save('indexed_post_types', ['post']);
    Settings::save(SearchWeights::SETTING, ['post' => ['post_title' => 4]]);

    [, $section] = importIndexing(['search_weights' => ['post' => ['post_title' => 6, 'content_text' => 1.5]]]);

    expect($section->rows)->toBe([[
        'field' => 'search_weights',
        'label' => 'Search weights',
        'before' => ['post: post_title 4'],
        'after' => ['post: post_title 6, content_text 1.5'],
        'status' => SectionPlan::CHANGED,
        'note' => null,
    ]]);
});

it('has nothing to change when the site weighs the same', function () {
    Settings::save('indexed_post_types', ['post']);
    Settings::save(SearchWeights::SETTING, ['post' => ['post_title' => 4.0, 'content_text' => 1.0]]);

    [$plan, $section] = importIndexing(['search_weights' => ['post' => ['content_text' => 1, 'post_title' => 4]]]);

    expect($section->rows[0]['status'])->toBe(SectionPlan::UNCHANGED)
        ->and($plan->changes())->toBeFalse();
});

it('forgets the weights of the site when the file has none', function () {
    Settings::save('indexed_post_types', ['post']);
    Settings::save(SearchWeights::SETTING, ['post' => ['post_title' => 4.0]]);

    [$plan] = importIndexing(['search_weights' => []]);
    Transfer::apply($plan);

    expect($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/'.SearchWeights::SETTING);
});

it('accepts the types and custom fields the same file indexes', function () {
    [$plan, $section] = importIndexing([
        'post_types' => ['page'],
        'meta_keys' => ['reference'],
        'search_weights' => ['page' => ['metas.reference' => 3]],
    ]);
    Transfer::apply($plan);

    expect($section->warnings)->toBe([])
        ->and(SearchWeights::configured())->toBe(['page' => ['metas.reference' => 3.0]]);
});

it('warns of a type or a field this site cannot weigh, and keeps the rest', function () {
    Settings::save('indexed_post_types', ['post']);

    [, $section] = importIndexing(['search_weights' => [
        'post' => ['post_title' => 5, 'metas.unknown' => 2],
        'book' => ['post_title' => 5],
    ]]);

    expect($section->data['search_weights'])->toBe(['post' => ['post_title' => 5.0]])
        ->and($section->warnings)->toBe([
            '“metas.unknown” cannot be searched on this site (its custom field is not indexed): dropped.',
            '“book” is not indexed on this site: its weights are dropped.',
        ]);
});

it('leaves the weights of the site alone when no type of the file is indexed here', function () {
    Settings::save('indexed_post_types', ['post']);
    Settings::save(SearchWeights::SETTING, ['post' => ['post_title' => 4.0]]);

    [$plan, $section] = importIndexing(['search_weights' => ['book' => ['post_title' => 5]]]);

    expect($section->data)->not->toHaveKey('search_weights')
        ->and($plan->changes())->toBeFalse();
});

it('refuses weights that are not numbers by field and type', function (mixed $weights) {
    [, $section] = importIndexing(['search_weights' => $weights]);

    expect($section->errors)->toBe(['“Search weights” must be numbers by field, by post type.'])
        ->and($section->data)->not->toHaveKey('search_weights');
})->with([
    'a string' => ['heavy'],
    'a list' => [[['post_title' => 1]]],
    'a type that is not a map' => [['post' => 3]],
    'a weight that is not a number' => [['post' => ['post_title' => 'a lot']]],
]);
