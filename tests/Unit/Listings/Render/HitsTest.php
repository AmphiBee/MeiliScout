<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Render;

use Pollora\MeiliScout\Listings\Render\Hits;

require_once __DIR__.'/support.php';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

it('asks Meilisearch for what a card reads and the listing\'s public metas only', function () {
    expect(Hits::fields(definition(['public_metas' => ['color', 'price']])))
        ->toBe(['ID', 'url', 'post_title', 'post_excerpt', 'post_date', 'post_type', 'taxonomies', 'metas.color', 'metas.price'])
        ->and(Hits::fields(definition()))->not->toContain('metas.color');
});

it('crops excerpts as WordPress counts them, at least a word', function (mixed $filtered, int $length) {
    if ($filtered !== null) {
        $GLOBALS['filters']['excerpt_length'] = $filtered;
    }

    expect(Hits::excerptLength())->toBe($length);
})->with([[null, 55], [20, 20], [0, 1]]);

it('reads the date names and format of the site', function () {
    expect(Hits::dateNames())->toBe([
        'format' => 'j F Y',
        'months' => ['January', 'February', 'March'],
        'monthsShort' => ['Jan', 'Feb', 'Mar'],
        'weekdays' => ['Sunday', 'Monday'],
        'weekdaysShort' => ['Sun', 'Mon'],
        'meridiem' => ['am' => 'am', 'pm' => 'pm', 'AM' => 'AM', 'PM' => 'PM'],
    ]);
});

it('writes a post\'s date like PHP does', function (string $format) {
    $names = [
        'format' => $format,
        'months' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        'monthsShort' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
        'weekdays' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
        'weekdaysShort' => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
        'meridiem' => ['am' => 'am', 'pm' => 'pm', 'AM' => 'AM', 'PM' => 'PM'],
    ];

    // Each suffix, Sunday and a weekday, midnight, noon and the afternoon
    foreach (['2026-03-01 00:05:09', '2026-03-02 12:00:00', '2026-03-03 15:30:45', '2026-03-04 11:59:59', '2026-03-11 01:00:00', '2026-03-12 13:00:00', '2026-03-13 23:00:00', '2026-03-21 02:00:00', '2005-12-31 00:00:00'] as $date) {
        expect(Hits::formatDate($names, $date))->toBe((new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format($format), $date);
    }
})->with(['d j D l N w', 'jS F Y', 'M m n y', 'a A g h G H i s', '\Y\\\\ Y / .']);

it('reads a day without a time as midnight, and nothing from what is not a date', function (string $date, string $written) {
    expect(Hits::formatDate(['format' => 'Y-m-d H:i', 'months' => [], 'monthsShort' => [], 'weekdays' => [], 'weekdaysShort' => [], 'meridiem' => []], $date))->toBe($written);
})->with([['2026-03-01', '2026-03-01 00:00'], ['yesterday', ''], ['', '']]);

it('makes a card of text only: entities decoded, a missing excerpt taken from the content', function () {
    $names = Hits::dateNames();
    $hit = Hits::fromDocument([
        'ID' => '12',
        'post_title' => 'A &amp; B',
        'post_excerpt' => '  ',
        '_formatted' => ['content_text' => ' Cropped &hellip; '],
        'metas' => ['flag' => true, 'off' => false, 'whole' => 3.0, 'part' => 2.5, 'list' => [4 => 1.0, 9 => 'x'], 'odd' => null, 'secret' => 'no'],
        'taxonomies' => ['category' => [['name' => 'R&amp;D', 'slug' => 'rd']]],
    ], ['flag', 'off', 'whole', 'part', 'list', 'odd', 'absent'], $names);

    expect($hit['id'])->toBe(12)
        ->and($hit['title'])->toBe('A & B')
        ->and($hit['excerpt'])->toBe('Cropped …')
        ->and($hit['date'])->toBe('')
        ->and($hit['dateLabel'])->toBe('')
        ->and((array) $hit['terms'])->toBe(['category' => [['name' => 'R&D', 'slug' => 'rd']]])
        ->and((array) $hit['metas'])->toBe(['flag' => '1', 'off' => '', 'whole' => '3', 'part' => '2.5', 'list' => ['1', 'x'], 'odd' => '', 'absent' => '']);
});
