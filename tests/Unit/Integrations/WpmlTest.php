<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Integrations;

use Pollora\MeiliScout\Integrations\Polylang;
use Pollora\MeiliScout\Integrations\Wpml;

use function Pollora\MeiliScout\Tests\SeoArea\filterAdded;
use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\pluginRuns;
use function Pollora\MeiliScout\Tests\SeoArea\restore;

require_once dirname(__DIR__).'/Listings/Seo/support.php';
require_once __DIR__.'/multilingualPlugins.php';

/**
 * WPML's SitePress, with these post types translatable and shown as translated.
 */
function sitepress(array $translatable = ['post', 'page'], array $asTranslated = []): object
{
    return $GLOBALS['sitepress'] = new class($translatable, $asTranslated)
    {
        public function __construct(private array $translatable, private array $asTranslated) {}

        public function get_translatable_documents(): array
        {
            return array_fill_keys($this->translatable, new \stdClass);
        }

        public function get_display_as_translated_documents(): array
        {
            return array_fill_keys($this->asTranslated, new \stdClass);
        }

        public function get_terms_args_filter(): void {}

        public function get_term_adjust_id(): void {}

        public function terms_clauses(): void {}
    };
}

function indexedWithLanguage(): void
{
    $GLOBALS['wp_options']['meiliscout_wpml_language_indexed'] = 1;
}

beforeEach(fn () => isolate());
afterEach(function () {
    unset($GLOBALS['seo_area_running']);
    restore();
});

it('registers once WordPress loaded the plugins', function (string $class) {
    $class === 'WPML' ? Wpml::boot() : Polylang::boot();
    $registrar = $class === 'WPML' ? Wpml::class : Polylang::class;

    expect($GLOBALS['actions']['plugins_loaded'])->toBe([['callback' => [$registrar, 'register'], 'priority' => 20]]);
})->with(['WPML', 'Polylang']);

it('adds nothing without its plugin', function () {
    pluginRuns();
    Wpml::register();
    Polylang::register();

    expect(wpCalls('add_filter'))->toBe([])
        ->and(Wpml::active())->toBeFalse();
});

it('declares Polylang\'s term_id query var handled', function () {
    pluginRuns('pll_current_language');

    Polylang::register();

    expect(filterAdded('meiliscout/supported_query_vars')(['s']))->toBe(['s', 'term_id']);
});

it('hooks indexing and queries when WPML runs', function () {
    pluginRuns('ICL_SITEPRESS_VERSION');

    Wpml::register();

    expect(array_column(wpCalls('add_filter'), 0))->toBe([
        'meiliscout/post/document', 'meiliscout/post/term_reader', 'meiliscout/post/filterable_attributes',
        'meiliscout/ignored_sql_filters', 'meiliscout/search_params', 'meiliscout/fallback_reason',
    ])
        ->and(filterAdded('meiliscout/post/term_reader')())->toBe([Wpml::class, 'withoutTermAdjustment'])
        ->and(filterAdded('meiliscout/post/filterable_attributes')(['post_type']))->toBe(['post_type', 'language'])
        ->and($GLOBALS['actions']['meiliscout/indexes_activated'][0]['callback'])->toBe([Wpml::class, 'indexed']);
});

it('writes a post\'s language in its document', function (mixed $details, string $language) {
    $GLOBALS['filters']['wpml_post_language_details'] = $details;

    expect(Wpml::document(['ID' => 4], new \WP_Post(4)))->toBe(['ID' => 4, 'language' => $language])
        ->and(Wpml::document([], '4'))->toBe(['language' => $language]);
})->with([
    'English' => [['language_code' => 'en'], 'en'],
    'no code' => [[], ''],
    'unknown' => [null, ''],
]);

it('reads terms without WPML\'s adjustment, and puts it back', function () {
    $sitepress = sitepress();
    wpStub('remove_filter', fn (string $hook): bool => $hook !== 'get_term');

    $read = Wpml::withoutTermAdjustment(function (): array {
        return [count(wpCalls('remove_filter')), count(wpCalls('add_filter'))];
    });

    expect($read)->toBe([3, 0])
        ->and(wpCalls('remove_filter'))->toBe([
            ['get_terms_args', [$sitepress, 'get_terms_args_filter'], 10],
            ['get_term', [$sitepress, 'get_term_adjust_id'], 1],
            ['terms_clauses', [$sitepress, 'terms_clauses'], 10],
        ])
        // Only what was hooked is hooked again
        ->and(wpCalls('add_filter'))->toBe([
            ['get_terms_args', [$sitepress, 'get_terms_args_filter'], 10, 2],
            ['terms_clauses', [$sitepress, 'terms_clauses'], 10, 3],
        ]);
});

it('puts WPML\'s adjustment back when the reading fails', function () {
    sitepress();
    wpStub('remove_filter', true);

    expect(fn () => Wpml::withoutTermAdjustment(fn () => throw new \RuntimeException('no terms')))->toThrow(\RuntimeException::class, 'no terms')
        ->and(wpCalls('add_filter'))->toHaveCount(3);
});

it('just reads without SitePress', function () {
    expect(Wpml::withoutTermAdjustment(fn (): string => 'read'))->toBe('read')
        ->and(wpCalls('remove_filter'))->toBe([]);
});

it('declares WPML\'s SQL harmless once the index has the language', function () {
    sitepress();

    expect(Wpml::ignored(['theirs']))->toBe(['theirs']);

    indexedWithLanguage();

    expect(Wpml::ignored(['theirs']))->toBe(['theirs', 'WPML_Query_Filter::posts_join_filter', 'WPML_Query_Filter::posts_where_filter', 'WPML_Display_As_Translated_Tax_Query::posts_where_filter']);
});

it('keeps WPML\'s SQL where a post type shows its original when untranslated', function () {
    sitepress(asTranslated: ['page']);
    indexedWithLanguage();

    expect(Wpml::ignored([]))->toBe([]);
});

it('remembers that a full indexation wrote the language, of the posts index', function () {
    Wpml::indexed(['taxonomies']);
    expect(Wpml::translatable())->toBeFalse();

    Wpml::indexed(['posts', 'taxonomies']);
    expect(Wpml::translatable())->toBeTrue();
});

it('filters a search to the current language, for the translatable types only', function (array $params, string $filter) {
    sitepress();
    indexedWithLanguage();
    $GLOBALS['filters']['wpml_current_language'] = 'en';

    expect(Wpml::searchParams($params, new \WP_Query)['filter'])->toBe($filter);
})->with([
    'no filter yet' => [[], "((language = 'en' AND post_type IN ['post', 'page']) OR post_type NOT IN ['post', 'page'])"],
    'an empty one' => [['filter' => ''], "((language = 'en' AND post_type IN ['post', 'page']) OR post_type NOT IN ['post', 'page'])"],
    'the query\'s own' => [['filter' => 'a = 1 OR b = 2'], "(a = 1 OR b = 2) AND ((language = 'en' AND post_type IN ['post', 'page']) OR post_type NOT IN ['post', 'page'])"],
]);

it('escapes the language it writes in the filter', function () {
    sitepress(['post']);
    indexedWithLanguage();
    $GLOBALS['filters']['wpml_current_language'] = "e'n";

    expect(Wpml::searchParams([], new \stdClass)['filter'])->toContain("language = 'e".chr(92)."'n'");
});

it('leaves a search alone', function (string $language, bool $indexed, bool $suppress, array $types) {
    sitepress($types);
    if ($indexed) {
        indexedWithLanguage();
    }
    $GLOBALS['filters']['wpml_current_language'] = $language;

    expect(Wpml::searchParams(['q' => 'x'], new \WP_Query(['suppress_filters' => $suppress])))->toBe(['q' => 'x']);
})->with([
    'all languages' => ['all', true, false, ['post']],
    'no language' => ['', true, false, ['post']],
    'before an indexation' => ['en', false, false, ['post']],
    'filters suppressed' => ['en', true, true, ['post']],
    'nothing translatable' => ['en', true, false, []],
]);

it('says why a query stays on MySQL', function (bool $indexed, array $asTranslated, array $vars, ?string $reason) {
    sitepress(asTranslated: $asTranslated);
    if ($indexed) {
        indexedWithLanguage();
    }
    $query = new \Pollora\MeiliScout\Listings\Query\ArrayQuery($vars);

    expect(Wpml::fallback(null, $query))->toBe($reason);
})->with([
    'before an indexation' => [false, [], [], 'wpml_not_indexed'],
    'a type shown as translated' => [true, ['page'], ['post_type' => ['page']], 'wpml_display_as_translated'],
    'another type' => [true, ['page'], ['post_type' => 'post'], null],
    'nothing shown as translated' => [true, [], ['post_type' => 'page'], null],
    'filters suppressed' => [false, [], ['suppress_filters' => true], null],
]);

it('keeps the reason another gave', function () {
    expect(Wpml::fallback('unsupported_arg:x', new \Pollora\MeiliScout\Listings\Query\ArrayQuery([])))->toBe('unsupported_arg:x');
});
