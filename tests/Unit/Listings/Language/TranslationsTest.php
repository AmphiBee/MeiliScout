<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Language;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Language\Polylang;
use Pollora\MeiliScout\Listings\Language\Translations;
use Pollora\MeiliScout\Listings\Language\Wpml;
use Pollora\MeiliScout\Listings\Query\ListingResult;
use Pollora\MeiliScout\Listings\Seo\SeoPolicy;
use Pollora\MeiliScout\Listings\State\ListingState;

use function Pollora\MeiliScout\Tests\Unit\Listings\declareListing;

use Pollora\MeiliScout\Tests\Unit\Listings\FakeLanguage;

use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\wpTerm;

require_once dirname(__DIR__).'/standIns.php';
require_once __DIR__.'/polylangStandIns.php';

const EN = 'https://example.test/page-5/';

beforeEach(function () {
    freshSite();
    wpStub('get_permalink', fn (int $post) => "https://example.test/page-{$post}/");
});
afterEach(fn () => forgetSite());

/**
 * A visitor on a listing in English; French has the page and the "news" term.
 */
function onListing(?ListingState $state = null, int $total = 20): FakeLanguage
{
    $language = new FakeLanguage('en', ['en', 'fr', 'de']);
    $language->posts = ['5:en' => 5, '5:fr' => 6];
    $language->terms = ['news' => wpTerm(1, 'news'), 'zen' => wpTerm(2, 'zen')];
    $language->translations = ['news:fr' => wpTerm(11, 'zactu'), 'zen:fr' => wpTerm(12, 'calme')];
    Languages::use($language);

    $definition = declareListing(['route' => ['page' => 5], 'facets' => [
        'category' => ['source' => 'taxonomy:category'],
        'color' => ['source' => 'meta:color'],
    ]]);
    $result = new ListingResult($definition, $state ?? new ListingState, null, [], null, null, [], $total);
    $view = SeoPolicy::evaluate($result, EN);
    \Closure::bind(fn () => SeoPolicy::$current = [$view, $result], null, SeoPolicy::class)();

    return $language;
}

test('away from a listing, the plugin\'s links are left alone', function () {
    expect(Translations::onListing())->toBeFalse()
        ->and(Translations::translationUrl('theirs', 'fr'))->toBe('theirs')
        ->and(Translations::hreflangs(['fr' => 'theirs']))->toBe(['fr' => 'theirs'])
        ->and(Translations::view('fr'))->toBeNull()
        ->and(Wpml::switcher(['fr' => ['url' => 'theirs']]))->toBe(['fr' => ['url' => 'theirs']]);
});

test('a language gets its page, its terms and page 1', function () {
    $language = onListing(new ListingState(['category' => ['news', 'zen'], 'color' => ['red']], [], '', 3));

    expect(Translations::translationUrl('theirs', 'fr'))->toBe('https://example.test/page-6/?category=calme,zactu&color=red')
        ->and($language->current)->toBe('en');
});

test('the current language is the view being shown', function () {
    onListing();

    expect(Translations::view('en'))->toBe(['url' => EN, 'indexable' => true]);
});

test('the plugin\'s link stays when a page or a term has no translation', function (string $language, array $values) {
    onListing(new ListingState($values));

    expect(Translations::translationUrl('theirs', $language))->toBe('theirs')
        ->and(Translations::view($language))->toBeNull();
})->with([
    'no page' => ['de', []],
    'no translated term' => ['de', ['category' => ['news']]],
    'a value that is no term' => ['fr', ['category' => ['nothing']]],
]);

test('a view is computed once per language', function () {
    $language = onListing();
    $first = Translations::view('fr');
    $language->posts = [];

    expect(Translations::view('fr'))->toBe($first);

    Translations::forget();

    expect(Translations::view('fr'))->toBeNull();
});

test('x-default and a language that is not one are left to the plugin', function (mixed $language) {
    onListing();

    expect(Translations::translationUrl('theirs', $language))->toBe('theirs');
})->with(['x-default', null]);

test('a translation without results may not be indexed', function () {
    onListing();

    expect(Translations::view('fr'))->toBe(['url' => 'https://example.test/page-6/', 'indexable' => false]);
});

test('hreflang keeps only the indexable translations', function () {
    onListing();

    expect(Translations::hreflangs(['en' => EN, 'fr' => 'https://example.test/page-6/', 'x-default' => EN, 'de' => 'theirs']))
        ->toBe(['en' => EN, 'x-default' => EN]);
});

test('a view that may not be indexed has no hreflang', function () {
    onListing(new ListingState(['color' => ['red']]));

    expect(Translations::hreflangs(['en' => EN]))->toBe([])
        ->and(Translations::hreflangs('not a list'))->toBe('not a list');
});

test('WPML\'s switcher links to the view in each language', function () {
    onListing();

    expect(Wpml::switcher(['fr' => ['url' => 'theirs', 'active' => 0], 'de' => ['url' => 'kept'], 'es' => []]))
        ->toBe(['fr' => ['url' => 'https://example.test/page-6/', 'active' => 0], 'de' => ['url' => 'kept'], 'es' => []]);
});

test('Polylang\'s own redirect is turned off on a listing', function () {
    onListing();
    $canonical = new \stdClass;
    wpStub('PLL', (object) ['canonical' => $canonical]);

    Polylang::keepCanonical();

    expect(wpCalls('remove_action'))->toBe([['template_redirect', [$canonical, 'check_canonical_url'], 4]]);
});
