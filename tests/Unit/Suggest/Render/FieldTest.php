<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Render;

use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Suggest\Definition\SuggestDefinition;
use Pollora\MeiliScout\Suggest\Render\Field;

use const Pollora\MeiliScout\Tests\Unit\Listings\Render\ESCAPED;
use const Pollora\MeiliScout\Tests\Unit\Listings\Render\HOSTILE;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\language;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

require_once dirname(__DIR__, 2).'/Listings/Render/support.php';

beforeEach(function () {
    renderWorld();
    wpStub('add_query_arg', fn (array $args, string $url): string => $args === [] ? $url : $url.'?'.http_build_query($args));
    wpStub('get_search_query', 'wordpress search');
});
afterEach(fn () => renderCleanup());

const TOKEN = ['value' => 'signed', 'exp' => 2000000000, 'host' => 'https://search.example.test', 'key' => 'not for the browser'];

function fieldHtml(array $definition = [], array $args = [], ?array $token = TOKEN): string
{
    return Field::render(SuggestDefinition::fromArray('search', $definition + ['sources' => [
        'posts' => ['post_types' => ['post'], 'label' => 'Content'],
        'terms' => ['type' => 'terms', 'taxonomies' => ['category'], 'label' => 'Categories'],
    ]]), $token, $args);
}

/** The context the client starts from. */
function fieldContext(array $definition = [], array $args = [], ?array $token = TOKEN): array
{
    $GLOBALS['wp_calls']['wp_interactivity_data_wp_context'] = [];
    fieldHtml($definition, $args, $token);

    return wpCalls('wp_interactivity_data_wp_context')[0][0];
}

it('escapes every text a theme or an editor gives the field', function () {
    $html = fieldHtml(
        ['sources' => ['posts' => ['post_types' => ['post'], 'label' => HOSTILE]]],
        ['label' => HOSTILE, 'placeholder' => HOSTILE, 'value' => HOSTILE, 'class' => HOSTILE, 'submit_text' => HOSTILE]
    );

    expect($html)->toStartWith('<div class="meiliscout-suggest '.ESCAPED.'" id="meiliscout-suggest-search-')
        ->toContain('-input">'.ESCAPED.'</label>')
        ->toContain('value="'.ESCAPED.'" placeholder="'.ESCAPED.'"')
        ->toContain('role="presentation">'.ESCAPED.'</div>')
        ->toContain('type="submit">'.ESCAPED.'</button>')
        // The default suggestion has an image of its own
        ->not->toContain('<img src=x');
});

it('shows the search of the results page back, sanitized then escaped', function () {
    $_GET['find'] = ' <b>oak</b> "table" ';

    $html = fieldHtml(['search_param' => 'find']);

    expect($html)->toContain('name="find" value="oak &quot;table&quot;"')
        ->and(wpCalls('wp_unslash'))->toBe([[' <b>oak</b> "table" ']])
        ->and(wpCalls('sanitize_text_field'))->toHaveCount(1);
});

it('reads WordPress\'s search without its own parameter in the request, escaped', function (string $param, array $get) {
    $_GET = $get;
    wpStub('get_search_query', HOSTILE);

    expect(fieldHtml(['search_param' => $param]))->toContain('value="'.ESCAPED.'"')
        ->and(wpCalls('get_search_query'))->toBe([[false]]);
})->with([
    'the search page\'s own' => ['s', ['s' => 'ignored']],
    'its parameter absent' => ['find', []],
    'its parameter not a text' => ['find', ['find' => ['a']]],
]);

it('sends the form to the results page, through esc_url', function () {
    wpStub('esc_url', fn (string $url): string => "URL[{$url}]");

    expect(fieldHtml(['results_url' => 'https://example.test/find/']))->toContain('method="get" action="URL[https://example.test/find/]"')
        ->and(fieldHtml())->toContain('action="URL[https://example.test/]"');
});

it('gives each field its own ids, its inputs and lists tied by them', function () {
    preg_match('/id="(meiliscout-suggest-search-\d+)"/', fieldHtml(), $first);
    $second = fieldHtml();

    expect($second)->not->toContain('id="'.$first[1].'"');

    preg_match('/id="(meiliscout-suggest-search-\d+)"/', $second, $id);
    expect($second)->toContain('for="'.$id[1].'-input"')
        ->toContain('aria-controls="'.$id[1].'-list"')
        ->toContain('id="'.$id[1].'-list" role="listbox"')
        ->toContain('aria-labelledby="'.$id[1].'-g1"')
        ->toContain('id="'.$id[1].'-g1" role="presentation">Categories</div>');
});

it('gives the client the token\'s value and expiry only, and where to search', function () {
    $context = fieldContext(['min_chars' => 3, 'debounce' => 50, 'search_param' => 'find'], ['value' => 'oak']);

    expect($context['ready'])->toBeTrue()
        ->and($context['transport'])->toBe('direct')
        ->and($context['token'])->toBe(['value' => 'signed', 'exp' => 2000000000])
        ->and($context['host'])->toBe('https://search.example.test')
        ->and($context['endpoint'])->toBe('https://example.test/wp-json/meiliscout/v1/suggest/search/token')
        ->and($context['searchEndpoint'])->toBe('https://example.test/wp-json/meiliscout/v1/suggest/search/search')
        ->and($context['minChars'])->toBe(3)
        ->and($context['debounce'])->toBe(50)
        ->and($context['param'])->toBe('find')
        ->and($context['query'])->toBe('oak')
        ->and($context['field'])->toBe('search')
        ->and($context['action'])->toBe('https://example.test/')
        ->and($context['allUrl'])->toBe('https://example.test/')
        ->and(array_column($context['groups'], 'key'))->toBe(['posts', 'terms'])
        ->and($context['plan']['sources'])->toHaveCount(2)
        ->and($context['labels'])->toHaveKeys(['post', 'category'])
        ->and($context['mobileLimit'])->toBe(Field::MOBILE_LIMIT);
});

it('stays a plain search without a token, unless WordPress searches for it', function (string $transport, bool $ready) {
    $context = fieldContext(['transport' => $transport], token: null);

    expect($context['ready'])->toBe($ready)
        ->and($context['token'])->toBeNull()
        ->and($context['host'])->toBe('');
})->with([['direct', false], ['rest', true]]);

it('asks the endpoints in the page\'s language', function () {
    Languages::use(language('fr'));

    expect(fieldContext()['endpoint'])->toEndWith('/token?lang=fr')
        ->and(fieldContext()['searchEndpoint'])->toEndWith('/search?lang=fr');
});

it('draws each group with its template, or the theme\'s JavaScript one', function () {
    $html = fieldHtml(['sources' => [
        'posts' => ['post_types' => ['post'], 'template' => '<b>hit</b>'],
        'terms' => ['type' => 'terms', 'taxonomies' => ['category'], 'template' => 'js:chip'],
    ]]);

    expect($html)->toContain('<template data-wp-each--hit="context.groups.0.hits"')
        ->toContain('<b>hit</b></div></template>')
        ->toContain('<div class="meiliscout-suggest__js" data-group="1" data-template="chip" data-wp-watch="callbacks.renderGroup"></div>')
        ->not->toContain('context.groups.1.hits"');
});

it('keeps recent searches, with a way to clear them, unless turned off', function () {
    expect(fieldHtml())->toContain('meiliscout-suggest__group--recent')->toContain('Clear recent searches')
        ->and(fieldHtml(['recent' => false]))->not->toContain('--recent')->not->toContain('Clear recent searches');
});

it('links to all the results unless turned off', function () {
    expect(fieldHtml())->toContain('data-wp-bind--href="context.allUrl" hidden>See all results</a>')
        ->and(fieldHtml(['see_all' => false]))->not->toContain('See all results');
});

it('submits with a named magnifier when the theme gives no text', function () {
    expect(fieldHtml(args: ['submit_text' => '  ']))
        ->toContain('<button class="meiliscout-suggest__submit" type="submit"><span class="screen-reader-text">Search</span><svg')
        ->not->toContain('meiliscout-suggest__submit--text')
        ->toContain('placeholder="Search…"')
        ->toContain('-input">Search</label>');
});
