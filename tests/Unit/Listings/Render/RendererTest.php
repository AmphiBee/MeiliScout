<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Render;

use Pollora\MeiliScout\Listings\Render\Renderer;
use Pollora\MeiliScout\Listings\State\ListingState;

require_once __DIR__.'/support.php';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

function part(string $part, array $args = [], ?ListingState $state = null, array $definition = [], array $partArgs = []): string
{
    $result = listingResult(definition($definition + $args), $state);
    seoView($result);

    return Renderer::part($result, BASE, $part, $partArgs);
}

it('shows the visitor\'s search back in the field, escaped', function () {
    $html = part('search', state: new ListingState(search: HOSTILE));

    expect($html)->toContain('value="'.ESCAPED.'"')
        ->and($html)->not->toContain('<img')
        ->and($html)->toContain('name="q"')
        ->and($html)->toContain('form="meiliscout-listing-projects-form"');
});

it('escapes a list facet\'s title, name in the URL and search label', function () {
    $html = part('facet', ['facets' => ['color' => ['source' => 'meta:color', 'label' => HOSTILE, 'param' => 'c"x', 'search' => true]]], partArgs: ['facet' => 'color']);

    expect($html)->toContain('<legend class="meiliscout-facet__title">'.ESCAPED.'</legend>')
        ->and($html)->toContain('name="c&quot;x"')
        ->and($html)->toContain('aria-label="Search in '.ESCAPED.'"')
        ->and($html)->not->toContain('<img')
        ->and($html)->toContain('data-facet="color"')
        ->and($html)->toContain('data-wp-context="{&quot;facet&quot;:&quot;color&quot;}"');
});

it('draws a list facet as its definition says', function (array $facet, array $present, array $absent) {
    $html = part('facet', ['facets' => ['color' => ['source' => 'meta:color', 'label' => 'Color'] + $facet]], partArgs: ['facet' => 'color']);

    foreach ($present as $needle) {
        expect($html)->toContain($needle);
    }
    foreach ($absent as $needle) {
        expect($html)->not->toContain($needle);
    }
})->with([
    'a plain list' => [[], ['meiliscout-facet meiliscout-facet--list"', 'type="checkbox"'], ['meiliscout-facet--chips', 'meiliscout-visually-hidden', 'data-meiliscout-facet-search']],
    'chips' => [['display' => 'chips'], ['meiliscout-facet--list meiliscout-facet--chips"'], ['meiliscout-visually-hidden']],
    'a searchable list' => [['search' => true], ['data-meiliscout-facet-search', 'No value matches.'], ['meiliscout-facet--chips']],
    'a yes/no, its title for screen readers only' => [['type' => 'boolean'], ['meiliscout-facet--boolean', 'meiliscout-facet__title meiliscout-visually-hidden'], []],
]);

it('asks for a number range with the facet\'s decimals as step', function (int $decimals, string $step) {
    $html = part('facet', ['facets' => ['price' => ['source' => 'meta:price', 'type' => 'range', 'label' => HOSTILE, 'decimals' => $decimals]]], partArgs: ['facet' => 'price']);

    expect($html)->toContain('type="number" inputmode="decimal" step="'.$step.'" data-wp-bind--placeholder="state.rangeMinLimit" name="price_min"')
        ->and($html)->toContain('data-wp-bind--placeholder="state.rangeMaxLimit" name="price_max"')
        ->and($html)->toContain('data-wp-bind--value="state.rangeMin"')
        ->and($html)->toContain('<span class="meiliscout-range__label">Min</span>')
        ->and($html)->toContain('<span class="meiliscout-range__label">Max</span>')
        ->and($html)->toContain('<legend class="meiliscout-facet__title">'.ESCAPED.'</legend>');
})->with([[0, '1'], [1, '0.1'], [3, '0.001']]);

it('asks for a date range with date pickers, from and to', function () {
    $html = part('facet', ['facets' => ['when' => ['source' => 'date', 'type' => 'range']]], partArgs: ['facet' => 'when']);

    expect($html)->toContain('type="date" data-wp-bind--min="state.rangeMinLimit" data-wp-bind--max="state.rangeMaxLimit" name="when_min"')
        ->and($html)->toContain('>From</span>')
        ->and($html)->toContain('>To</span>')
        ->and($html)->not->toContain('type="number"');
});

it('offers the sorts with the current one selected, their keys and labels escaped', function (string $sort, string $selected) {
    $sorts = ['a"b' => ['label' => HOSTILE, 'orderby' => 'date'], 'title' => ['label' => 'Title', 'orderby' => 'title']];
    $html = part('sort', ['sorts' => $sorts, 'default_sort' => 'title'], new ListingState(sort: $sort));

    expect($html)->toContain('<option value="a&quot;b"'.($selected === 'a"b' ? " selected='selected'" : '').'>'.ESCAPED.'</option>')
        ->and($html)->toContain('<option value="title"'.($selected === 'title' ? " selected='selected'" : '').'>Title</option>')
        ->and($html)->toContain('name="sort" form="meiliscout-listing-projects-form"');
})->with(['the default' => ['', 'title'], 'the visitor\'s' => ['a"b', 'a"b']]);

it('offers no sort when there is only one', function () {
    expect(part('sort', ['sorts' => ['recent' => ['label' => 'Newest', 'orderby' => 'date']]]))
        ->not->toContain('<select');
});

it('prints the SEO rule\'s heading escaped, its text and answers through wp_kses_post', function () {
    wpStub('wp_kses_post', fn (string $html): string => 'KSES['.$html.']');
    $result = listingResult();
    seoView($result, HOSTILE, 'Intro', [['question' => HOSTILE, 'answer' => 'Answer']]);

    $intro = Renderer::intro($result, BASE);
    $faq = Renderer::faq($result, BASE);

    expect($intro)->toContain('<h1 class="meiliscout-listing__heading">'.ESCAPED.'</h1>')
        ->and($intro)->toContain('<div class="meiliscout-listing__text"><p>KSES[Intro]</p></div>')
        ->and($intro)->toContain('data-wp-router-region="meiliscout-listing-projects-intro"')
        ->and($faq)->toContain('<summary class="meiliscout-faq__question">'.ESCAPED.'</summary>')
        ->and($faq)->toContain('<div class="meiliscout-faq__answer"><p>KSES[Answer]</p></div>')
        ->and($faq)->toContain('data-wp-router-region="meiliscout-listing-projects-faq"')
        ->and($intro.$faq)->not->toContain('<img');
});

it('keeps empty SEO regions for a fragment to fill', function () {
    $result = listingResult();
    seoView($result);

    expect(Renderer::intro($result, BASE))->toEndWith('data-wp-bind--hidden="state.ruleStale"></div>')
        ->and(Renderer::faq($result, BASE))->toEndWith('data-wp-bind--hidden="state.ruleStale"></div>');
});

it('sends the form and the reset link to the listing\'s page through esc_url', function () {
    wpStub('esc_url', fn (string $url): string => 'URL['.$url.']');
    $result = listingResult();
    seoView($result);
    $html = Renderer::listing($result, BASE);

    expect($html)->toContain('method="get" action="URL['.BASE.']"')
        ->and($html)->toContain('data-meiliscout="reset" href="URL['.BASE.']"');
});

it('puts the whole listing together, each facet in the one form', function () {
    $result = listingResult(state: new ListingState(search: 'oak'));
    seoView($result, 'Our projects');
    $html = Renderer::listing($result, BASE);

    expect(substr_count($html, '<form '))->toBe(1)
        ->and($html)->toContain('id="meiliscout-listing-projects" class="meiliscout-listing alignwide"')
        ->and($html)->toContain('data-wp-context="{&quot;listing&quot;:&quot;projects&quot;}"')
        ->and($html)->toContain('value="oak"')
        ->and($html)->toContain('data-facet="category"')
        ->and($html)->toContain('data-facet="color"')
        ->and($html)->toContain('data-facet="price"')
        ->and($html)->toContain('meiliscout-sort__select')
        ->and($html)->toContain('meiliscout-listing__total')
        ->and($html)->toContain('meiliscout-active')
        ->and($html)->toContain('meiliscout-listing__apply meiliscout-button meiliscout-button--primary')
        ->and($html)->toContain('See the results')
        ->and($html)->toContain('data-meiliscout="results"')
        ->and($html)->toContain('data-meiliscout="pagination"')
        ->and($html)->toContain('Our projects')
        ->and($html)->toContain('data-meiliscout="faq"')
        ->and($html)->toContain('<h2 id="meiliscout-listing-projects-panel-title" class="meiliscout-panel__title">Filters</h2>')
        // The form was printed: no part prints it again
        ->and(Renderer::formOnce($result, BASE))->toBe('')
        ->and(Renderer::part($result, BASE, 'total'))->not->toContain('<form ');
});

it('leaves the search field out when asked', function () {
    $result = listingResult();
    seoView($result);

    expect(Renderer::listing($result, BASE, ['search' => false]))->not->toContain('meiliscout-search__input');
});

it('prints the empty form once, with the first part of a listing', function () {
    $result = listingResult();
    seoView($result);

    $first = Renderer::part($result, BASE, 'total');
    $second = Renderer::part($result, BASE, 'active');

    expect($first)->toStartWith('<form id="meiliscout-listing-projects-form"')
        ->and($first)->toContain('data-meiliscout-contract="')
        ->and($first)->toContain('data-wp-on--input="actions.input"></form><div class="meiliscout-part meiliscout-part--total" data-meiliscout-part="total"')
        ->and($second)->toStartWith('<div class="meiliscout-part meiliscout-part--active"');

    Renderer::forgetForms();

    expect(Renderer::formOnce($result, BASE))->toStartWith('<form id="meiliscout-listing-projects-form"')
        ->and(Renderer::formOnce($result, BASE))->toBe('');
});

it('renders each part by its name', function (string $name, string $marker) {
    $result = listingResult();
    seoView($result, 'Heading', '', [['question' => 'Why?', 'answer' => 'Because']]);

    expect(Renderer::part($result, BASE, $name))->toContain('data-meiliscout-part="'.$name.'"')->toContain($marker);
})->with([
    ['intro', 'meiliscout-listing__heading'],
    ['faq', 'meiliscout-faq__item'],
    ['search', 'meiliscout-search__input'],
    ['facets', 'data-facet="price"'],
    ['sort', 'meiliscout-sort__select'],
    ['total', 'state.totalLabel'],
    ['active', 'actions.removeFilter'],
    ['apply', 'type="submit" form="meiliscout-listing-projects-form"'],
    ['reset', 'data-meiliscout="reset"'],
    ['results', 'data-meiliscout="results"'],
    ['pagination', 'aria-label="Pages"'],
]);

it('refuses a part or a facet the listing does not have', function (string $name, array $args, string $message) {
    expect(fn () => Renderer::part(listingResult(), BASE, $name, $args))->toThrow(\InvalidArgumentException::class, $message);
})->with([
    ['nope', [], 'Unknown listing part "nope": intro, search,'],
    ['facet', ['facet' => 'size'], 'The listing "projects" has no facet "size".'],
    ['facet', [], 'The listing "projects" has no facet "".'],
]);

it('says that nothing matches when there is no query or no post', function () {
    expect(Renderer::region(listingResult()))->toContain('<p class="meiliscout-results__empty">No results match these filters.</p>')
        ->toContain('id="meiliscout-listing-projects-results"')
        ->toContain('data-wp-router-region="meiliscout-listing-projects"')
        ->not->toContain('<template');
});

it('binds the client transport\'s cards to the store: the definition\'s card', function () {
    $html = Renderer::region(listingResult(definition(['transport' => 'client', 'client_card' => '<b data-wp-text="context.hit.title"></b>']), hits: []));

    expect($html)->toContain('data-wp-each--hit="state.hits"')
        ->toContain('<li class="meiliscout-result"><b data-wp-text="context.hit.title"></b></li>')
        ->toContain('data-wp-bind--hidden="state.hasHits">No results match these filters.</p>');
});

it('binds the client transport\'s cards with the theme\'s template, else a default one', function () {
    $result = listingResult(hits: []);

    expect(Renderer::region($result))->toContain('<a data-wp-bind--href="context.hit.url" data-wp-text="context.hit.title"></a>')
        ->and(wpCalls('locate_template'))->toBe([['meiliscout/client-card.php']]);

    wpStub('locate_template', '/theme/meiliscout/client-card.php');
    wpStub('load_template', function (): void {
        echo '<i>theme card</i>';
    });

    expect(Renderer::region($result))->toContain('<li class="meiliscout-result"><i>theme card</i></li>')
        ->and(wpCalls('load_template'))->toBe([['/theme/meiliscout/client-card.php', false]]);
});

it('sends a fragment every router region', function () {
    $result = listingResult();
    seoView($result, 'Heading');

    expect(Renderer::regions($result, BASE))
        ->toContain('data-meiliscout="results"')
        ->toContain('data-meiliscout="intro"')
        ->toContain('data-meiliscout="faq"');
});

it('wraps a dialog and its button, title and id escaped', function () {
    $html = Renderer::panel('p"1', HOSTILE, '<em>body</em>', '<em>footer</em>', 2);

    expect($html)->toContain('aria-controls="p&quot;1" data-meiliscout-panel="p&quot;1">'.ESCAPED.' <span class="meiliscout-button__count">(2)</span></button>')
        ->toContain('<h2 id="p&quot;1-title" class="meiliscout-panel__title">'.ESCAPED.'</h2>')
        ->toContain('<dialog id="p&quot;1" class="meiliscout-panel" aria-labelledby="p&quot;1-title">')
        ->toContain('<div class="meiliscout-panel__body"><em>body</em></div><div class="meiliscout-panel__footer"><em>footer</em></div></dialog>')
        ->not->toContain('<img');
});

it('shows no count and no footer when there are none', function () {
    expect(Renderer::panel('p', 'Filters', ''))
        ->not->toContain('meiliscout-button__count')
        ->not->toContain('meiliscout-panel__footer');
});

it('keeps an inline panel open, its button hidden, its count following the state', function () {
    expect(Renderer::panel('p', 'Filters', '', '', 5, true))
        ->toContain('meiliscout-panel__open meiliscout-panel__open--inline"')
        ->toContain('data-meiliscout-panel="p" hidden>')
        ->toContain('class="meiliscout-panel meiliscout-panel--inline" aria-labelledby="p-title" open data-wp-init="callbacks.panel">')
        ->toContain('data-wp-text="state.filterCountLabel"')
        ->not->toContain('(5)');
});

it('labels the pagination\'s items', function (string $kind, string $label) {
    expect(Renderer::pageLabel(['kind' => $kind, 'page' => 7]))->toBe($label);
})->with([['previous', 'Previous'], ['next', 'Next'], ['dots', '…'], ['number', '7']]);
