<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Language;

use Pollora\MeiliScout\Listings\Language\Translations;
use Pollora\MeiliScout\Listings\Language\Wpml;

use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\wpTerm;

require_once dirname(__DIR__).'/standIns.php';

beforeEach(fn () => freshSite());
afterEach(fn () => forgetSite());

/** What a WPML filter answers. */
function wpml(string $filter, mixed $answer): void
{
    $GLOBALS['filters']["wpml_{$filter}"] = $answer;
}

test('WPML is not active without its constant', function () {
    expect(Wpml::active())->toBeFalse();
});

test('the current language is WPML\'s, none while it shows all of them', function (string $answer, string $current) {
    wpml('current_language', $answer);

    expect((new Wpml)->current())->toBe($current);
})->with([['fr', 'fr'], ['all', ''], ['', '']]);

test('it reads WPML\'s languages and their locales', function () {
    wpml('default_language', 'en');
    wpml('active_languages', ['en' => ['default_locale' => 'en_GB'], 'fr' => []]);
    wpStub('get_locale', 'en_US');
    $adapter = new Wpml;

    expect($adapter->default())->toBe('en')
        ->and($adapter->languages())->toBe(['en', 'fr'])
        ->and($adapter->locale('en'))->toBe('en_GB')
        ->and($adapter->locale('fr'))->toBe('en_US');
});

test('a post is the translation WPML gives, none when it gives none', function (mixed $answer, ?int $expected) {
    wpml('object_id', $answer);
    wpStub('get_post_type', 'page');

    expect((new Wpml)->post(5, 'fr'))->toBe($expected);
})->with([['8', 8], [0, null]]);

test('languages of posts and terms come from WPML\'s details', function () {
    $adapter = new Wpml;
    $term = wpTerm(1, 'news');

    expect($adapter->postLanguage(5))->toBe('')
        ->and($adapter->termLanguage($term))->toBe('');

    wpml('post_language_details', ['language_code' => 'fr']);
    wpml('element_language_details', (object) ['language_code' => 'de']);

    expect($adapter->postLanguage(5))->toBe('fr')
        ->and($adapter->termLanguage($term))->toBe('de');
});

test('a term is translated through WPML', function () {
    $french = wpTerm(4, 'actu');
    $GLOBALS['terms'] = [4 => $french];

    wpml('object_id', 4);
    expect((new Wpml)->translateTerm(wpTerm(3, 'news'), 'fr'))->toBe($french);

    wpml('object_id', null);
    expect((new Wpml)->translateTerm(wpTerm(3, 'news'), 'fr'))->toBeNull();

    unset($GLOBALS['terms']);
});

test('a term is found by its slug', function () {
    $term = wpTerm(4, 'actu');
    wpStub('get_terms', [$term]);

    expect((new Wpml)->findTerm('actu', 'category'))->toBe($term)
        ->and(wpCalls('get_terms')[0][0])->toBe(['taxonomy' => 'category', 'slug' => 'actu', 'hide_empty' => false, 'number' => 1]);

    wpStub('get_terms', []);
    expect((new Wpml)->findTerm('nothing', 'category'))->toBeNull();
});

test('a callback runs in another language, then the previous one is restored, even on failure', function () {
    wpml('current_language', 'en');

    expect(fn () => (new Wpml)->in('fr', fn () => throw new \LogicException('boom')))->toThrow(\LogicException::class)
        ->and(wpCalls('do_action'))->toBe([['wpml_switch_language', 'fr'], ['wpml_switch_language', 'en']]);
});

test('nothing is switched for the current or no language', function (string $language) {
    wpml('current_language', 'en');

    expect((new Wpml)->in($language, fn () => 'ran'))->toBe('ran')
        ->and(wpCalls('do_action'))->toBe([]);
})->with(['en', '']);

test('the base filter is the index integration\'s, and WPML\'s links are hooked', function () {
    (new Wpml)->boot();

    expect((new Wpml)->baseArgs(['a' => 1]))->toBe(['a' => 1])
        ->and(wpCalls('add_filter'))->toBe([
            ['wpml_alternate_hreflang', [Translations::class, 'translationUrl'], 10, 2],
            ['wpml_hreflangs', [Translations::class, 'hreflangs']],
            ['icl_ls_languages', [Wpml::class, 'switcher']],
        ]);
});
