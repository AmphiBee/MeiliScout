<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Pollora\MeiliScout\Services\MetaValueFlags;
use Pollora\MeiliScout\Services\SearchFallbacks;

require_once __DIR__.'/indexingDoubles.php';

const FALLBACKS = 'meiliscout/search_fallbacks';

function thisHour(): int
{
    return time() - time() % 3600;
}

beforeEach(fn () => freshIndexingState());
afterEach(fn () => restoreIndexingState());

it('flags the keys a document filter changed, added or removed', function () {
    MetaValueFlags::noteAltered(['kept' => '1', 'changed' => '1', 'removed' => '1'], ['kept' => '1', 'changed' => 1, 'added' => '2']);
    MetaValueFlags::flush();

    expect(array_keys(get_option('meiliscout/meta_value_flags')))->toBe(['changed', 'removed', 'added'])
        ->and(MetaValueFlags::has('changed', MetaValueFlags::ALTERED))->toBeTrue()
        ->and(MetaValueFlags::has('kept', MetaValueFlags::ALTERED))->toBeFalse()
        ->and(array_column($GLOBALS['actions']['shutdown'], 'callback'))->toBe([[MetaValueFlags::class, 'flush']]);
});

it('keeps the flags of term metas apart', function () {
    MetaValueFlags::note('color', [['a']], 'term');
    MetaValueFlags::flush();

    expect(MetaValueFlags::of('color', 'term'))->toBe([MetaValueFlags::STRUCTURED => true])
        ->and(MetaValueFlags::of('color'))->toBe([]);
});

it('notes nothing for a key without values', function () {
    MetaValueFlags::note('color', []);
    MetaValueFlags::flush();

    expect(get_option('meiliscout/meta_value_flags', 'none'))->toBe('none')
        ->and($GLOBALS['actions'])->toBe([]);
});

it('adds the flags noted during a full indexation to its run too', function () {
    update_option('meiliscout/meta_value_flags', ['old' => [MetaValueFlags::EMPTY => true]]);
    MetaValueFlags::startRun();
    MetaValueFlags::note('price', [10]);

    MetaValueFlags::flush();

    expect(get_option('meiliscout/meta_value_flags'))->toHaveKeys(['old', 'price'])
        ->and(get_option('meiliscout/meta_value_flags_run'))->toBe(['price' => [MetaValueFlags::NUMERIC => true]]);
});

it('sorts on a key only when Meilisearch would order it as MySQL does', function (array $flags, bool $sortable) {
    update_option('meiliscout/meta_value_flags', ['key' => array_fill_keys($flags, true)]);

    expect(MetaValueFlags::sortable('key'))->toBe($sortable);
})->with([
    'nothing noted' => [[], true],
    'numbers' => [[MetaValueFlags::NUMERIC], true],
    'texts' => [[MetaValueFlags::NON_NUMERIC], true],
    'numbers and texts' => [[MetaValueFlags::NUMERIC, MetaValueFlags::NON_NUMERIC], false],
    'several values' => [[MetaValueFlags::MULTIPLE], false],
    'serialized' => [[MetaValueFlags::STRUCTURED], false],
    'empty' => [[MetaValueFlags::EMPTY], false],
    'altered' => [[MetaValueFlags::ALTERED], false],
]);

it('adds the fallbacks of a request to the hour\'s count, written at shutdown', function () {
    update_option(FALLBACKS, [thisHour() => [SearchFallbacks::ERROR => 2]]);

    SearchFallbacks::record(SearchFallbacks::ERROR);
    SearchFallbacks::record(SearchFallbacks::ERROR);
    SearchFallbacks::record(SearchFallbacks::UNREACHABLE);
    SearchFallbacks::flush();

    expect(get_option(FALLBACKS)[thisHour()])->toBe([SearchFallbacks::ERROR => 4, SearchFallbacks::UNREACHABLE => 1])
        ->and(array_column($GLOBALS['actions']['shutdown'], 'callback'))->toBe([[SearchFallbacks::class, 'flush']]);
});

it('does not count the queries run for diagnostics', function () {
    $result = SearchFallbacks::withoutRecording(function (): string {
        SearchFallbacks::record(SearchFallbacks::ERROR);

        return 'done';
    });
    SearchFallbacks::record('after');
    SearchFallbacks::flush();

    expect($result)->toBe('done')
        ->and(SearchFallbacks::lastDay()['reasons'])->toBe(['after' => 1]);
});

it('keeps the fifty most frequent reasons of an hour', function () {
    foreach (range(1, 50) as $number) {
        SearchFallbacks::record("reason {$number}");
        SearchFallbacks::record("reason {$number}");
    }
    SearchFallbacks::record('rare');
    SearchFallbacks::flush();

    expect(get_option(FALLBACKS)[thisHour()])->toHaveCount(50)->not->toHaveKey('rare');
});

it('sums the last day by reason, errors, metas and hybrid searches apart', function () {
    update_option(FALLBACKS, [
        thisHour() - 24 * 3600 => [SearchFallbacks::ERROR => 100],
        thisHour() - 23 * 3600 => ['error' => 1, 'meta' => 2],
        thisHour() => [SearchFallbacks::ERROR => 3, 'unindexed_meta:price' => 4, 'build_error' => 5, 'unsupported_arg:author' => 6, SearchFallbacks::HYBRID_FALLBACK => 7],
    ]);

    $day = SearchFallbacks::lastDay();

    expect($day)->toMatchArray(['total' => 21, 'error' => 9, 'meta' => 6, 'hybrid' => 7])
        ->and(array_keys($day['reasons']))->toBe(['unsupported_arg:author', 'build_error', SearchFallbacks::ERROR, 'unindexed_meta:price', SearchFallbacks::UNINDEXED_META]);
});

it('counts nothing from a corrupted option', function () {
    update_option(FALLBACKS, 'corrupted');

    expect(SearchFallbacks::lastDay())->toMatchArray(['total' => 0, 'reasons' => []]);
});
