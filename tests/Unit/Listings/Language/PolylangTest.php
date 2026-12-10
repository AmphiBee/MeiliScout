<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Language;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Language\NoLanguage;
use Pollora\MeiliScout\Listings\Language\Polylang;
use Pollora\MeiliScout\Listings\Language\Translations;
use Pollora\MeiliScout\Tests\Unit\Listings\FakeLanguage;

use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\wpTerm;

require_once dirname(__DIR__).'/standIns.php';
require_once __DIR__.'/polylangStandIns.php';

beforeEach(fn () => freshSite());
afterEach(fn () => forgetSite());

/** Polylang's object, knowing French. */
function pll(): object
{
    $pll = (object) ['curlang' => 'before', 'model' => new class
    {
        public function get_language(string $slug): object|false
        {
            return $slug === 'fr' ? (object) ['slug' => 'fr', 'locale' => 'fr_FR'] : false;
        }
    }];
    wpStub('PLL', $pll);

    return $pll;
}

test('a site without a multilingual plugin has one language', function () {
    $adapter = Languages::adapter();
    $term = wpTerm(1, 'news');
    wpStub('get_locale', 'en_US');
    $GLOBALS['tax_terms'] = [$term];

    expect($adapter)->toBeInstanceOf(NoLanguage::class)
        ->and(Languages::adapter())->toBe($adapter)
        ->and(Languages::current())->toBe('')
        ->and($adapter->default())->toBe('')
        ->and($adapter->languages())->toBe([])
        ->and($adapter->locale('fr'))->toBe('en_US')
        ->and($adapter->post(5, 'fr'))->toBe(5)
        ->and($adapter->postLanguage(5))->toBe('')
        ->and($adapter->termLanguage($term))->toBe('')
        ->and($adapter->translateTerm($term, 'fr'))->toBe($term)
        ->and($adapter->findTerm('news', 'category'))->toBe($term)
        ->and($adapter->findTerm('nothing', 'category'))->toBeNull()
        ->and($adapter->in('fr', fn () => 'ran'))->toBe('ran')
        ->and($adapter->baseArgs(['a' => 1]))->toBe(['a' => 1]);

    unset($GLOBALS['tax_terms']);
});

test('a filter may replace the adapter, but not with something else', function (mixed $filtered, string $class) {
    $GLOBALS['filters']['meiliscout/listings/language_adapter'] = $filtered;

    expect(Languages::adapter())->toBeInstanceOf($class);
})->with([
    'another adapter' => [new FakeLanguage, FakeLanguage::class],
    'anything else' => ['polylang', NoLanguage::class],
]);

test('the adapter boots early on init', function () {
    $adapter = new FakeLanguage;
    Languages::use($adapter);
    Languages::boot();

    expect($GLOBALS['actions']['init'][0]['priority'])->toBe(1)->and($adapter->booted)->toBe(0);

    $GLOBALS['actions']['init'][0]['callback']();

    expect($adapter->booted)->toBe(1);
});

test('Polylang is not active without its functions', function () {
    expect(Polylang::active())->toBeFalse();
});

test('it reads Polylang\'s languages', function () {
    pll();
    wpStub('pll_current_language', 'fr');
    wpStub('pll_default_language', 'en');
    wpStub('pll_languages_list', ['en', 'fr']);
    wpStub('pll_get_post_language', 'fr');
    wpStub('pll_get_term_language', 'en');
    wpStub('get_locale', 'en_US');
    $polylang = new Polylang;

    expect($polylang->current())->toBe('fr')
        ->and($polylang->default())->toBe('en')
        ->and($polylang->languages())->toBe(['en', 'fr'])
        ->and(wpCalls('pll_languages_list'))->toBe([[['fields' => 'slug']]])
        ->and($polylang->locale('fr'))->toBe('fr_FR')
        ->and($polylang->locale('xx'))->toBe('en_US')
        ->and($polylang->postLanguage(5))->toBe('fr')
        ->and($polylang->termLanguage(wpTerm(3, 'a')))->toBe('en')
        ->and(wpCalls('pll_get_term_language'))->toBe([[3]]);
});

test('a post is its translation, itself when its type is not translated', function (bool $translatable, int $translation, ?int $expected) {
    wpStub('get_post_type', 'page');
    wpStub('pll_is_translated_post_type', $translatable);
    wpStub('pll_get_post', $translation);

    expect((new Polylang)->post(5, 'fr'))->toBe($expected);
})->with([
    'translated' => [true, 8, 8],
    'missing' => [true, 0, null],
    'untranslatable type' => [false, 0, 5],
]);

test('a term is its translation, itself when its taxonomy is not translated', function () {
    $term = wpTerm(3, 'news');
    $french = wpTerm(4, 'actu');
    $GLOBALS['terms'] = [4 => $french];
    $polylang = new Polylang;

    expect($polylang->translateTerm($term, 'fr'))->toBeNull();

    wpStub('pll_get_term', 4);
    expect($polylang->translateTerm($term, 'fr'))->toBe($french);

    wpStub('pll_is_translated_taxonomy', false);
    expect($polylang->translateTerm($term, 'fr'))->toBe($term);

    unset($GLOBALS['terms']);
});

test('a term is found by slug in every language', function (mixed $answer, bool $found) {
    wpStub('get_terms', $answer);

    expect((new Polylang)->findTerm('actu', 'category') !== null)->toBe($found)
        ->and(wpCalls('get_terms')[0][0])->toBe(['taxonomy' => 'category', 'slug' => 'actu', 'hide_empty' => false, 'lang' => '', 'number' => 1]);
})->with([
    'there' => fn () => [[wpTerm(4, 'actu')], true],
    'not there' => [[], false],
    'an error' => fn () => [new \WP_Error('x'), false],
]);

test('a callback runs in another language, which is then restored', function (bool $switched) {
    $pll = pll();
    wpStub('pll_current_language', 'en');
    wpStub('switch_to_locale', $switched);

    $inside = (new Polylang)->in('fr', fn () => $pll->curlang->slug);

    expect($inside)->toBe('fr')
        ->and($pll->curlang)->toBe('before')
        ->and(wpCalls('switch_to_locale'))->toBe([['fr_FR']])
        ->and(wpCalls('restore_previous_locale'))->toHaveCount($switched ? 1 : 0);
})->with([true, false]);

test('the language is restored when the callback fails', function () {
    $pll = pll();

    expect(fn () => (new Polylang)->in('fr', fn () => throw new \LogicException('boom')))->toThrow(\LogicException::class)
        ->and($pll->curlang)->toBe('before');
});

test('nothing is switched for the current or an unknown language', function (string $language) {
    pll();
    wpStub('pll_current_language', 'fr');

    expect((new Polylang)->in($language, fn () => 'ran'))->toBe('ran')
        ->and(wpCalls('switch_to_locale'))->toBe([]);
})->with(['fr', 'xx']);

test('translated post types are filtered to the language, the listing\'s clauses kept', function (array $base, array $expected) {
    wpStub('pll_current_language', 'fr');

    $args = (new Polylang)->baseArgs(['post_type' => ['post'], 'tax_query' => $base]);

    expect($args['tax_query'])->toBe(['relation' => 'AND', ['taxonomy' => 'language', 'field' => 'slug', 'terms' => ['fr']], ...$expected]);
})->with([
    'alone' => [[], []],
    'with a base' => [[['taxonomy' => 'category']], [[['taxonomy' => 'category']]]],
]);

test('no language filter without a language or a translated type', function (mixed $current, bool $translated) {
    wpStub('pll_current_language', $current);
    wpStub('pll_is_translated_post_type', $translated);

    expect((new Polylang)->baseArgs(['post_type' => ['post']]))->toBe(['post_type' => ['post']]);
})->with([
    'no language' => [false, true],
    'untranslated types' => ['fr', false],
]);

test('it hooks Polylang\'s switcher, hreflang and canonical', function () {
    (new Polylang)->boot();

    expect(wpCalls('add_filter'))->toBe([
        ['pll_translation_url', [Translations::class, 'translationUrl'], 10, 2],
        ['pll_rel_hreflang_attributes', [Translations::class, 'hreflangs']],
    ])->and($GLOBALS['actions']['template_redirect'])->toBe([['callback' => [Polylang::class, 'keepCanonical'], 'priority' => 3]]);
});

test('Polylang\'s redirect stays off a listing only', function () {
    pll()->canonical = new \stdClass;

    Polylang::keepCanonical();

    expect(wpCalls('remove_action'))->toBe([]);
});
