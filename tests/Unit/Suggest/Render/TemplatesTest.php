<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Render;

use Pollora\MeiliScout\Suggest\Definition\SuggestDefinition;
use Pollora\MeiliScout\Suggest\Definition\SuggestSource;
use Pollora\MeiliScout\Suggest\Render\Templates;
use Pollora\MeiliScout\Suggest\Template\Hit;
use Pollora\MeiliScout\Suggest\Template\SuggestTemplate;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\bladeFactory;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\captureErrorLog;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\errorLog;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

use Twig\Environment;
use Twig\Loader\ArrayLoader;

require_once dirname(__DIR__, 2).'/Listings/Render/support.php';

const WRAPPED = '<div class="meiliscout-suggest__option" role="option" tabindex="-1" data-wp-bind--id="context.hit.optionId" data-wp-bind--aria-selected="state.selected" data-wp-class--is-active="state.active">';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

/** @return array{markup: string, fields: list<string>, js: string|null} */
function compiled(mixed $template, array $source = []): array
{
    $definition = SuggestDefinition::fromArray('search', ['sources' => ['posts' => $source + ['post_types' => ['post']] + ($template === null ? [] : ['template' => $template])]]);

    return Templates::forDefinition($definition)['posts'];
}

it('draws a suggestion by default: image, marked title and type, as one option', function () {
    $compiled = compiled(null);

    expect($compiled['markup'])->toStartWith('<a class="meiliscout-suggest__option" role="option"')
        ->toContain('data-wp-bind--href="context.hit.url"')
        ->toContain('data-wp-bind--src="context.hit.image"')
        ->toContain('data-wp-bind--hidden="!context.hit.image"')
        ->toContain('context.hit.titleParts')
        ->toContain('data-wp-text="context.hit.meta"')
        ->not->toContain('<div class="meiliscout-suggest__option"')
        ->and($compiled['js'])->toBeNull()
        ->and($compiled['fields'])->toBe(['ID', 'post_title', 'url', 'post_type', 'thumbnail']);
});

it('reads the term fields of a source of terms', function () {
    expect(Templates::defaultFields(new SuggestSource('t', 'terms', ['category'], 3, '')))->toBe(['term_id', 'name', 'url', 'taxonomy', 'count']);
});

it('reads the fields the source asks for besides, each once', function () {
    expect(compiled(null, ['fields' => ['post_date', 'post_title']])['fields'])->toBe(['ID', 'post_title', 'url', 'post_type', 'thumbnail', 'post_date']);
});

it('makes an option of a template that is not one, and leaves one that is', function () {
    $option = '<b data-wp-bind--id="context.hit.optionId"></b>';

    expect(compiled('  <b>x</b> ')['markup'])->toBe(WRAPPED.'<b>x</b></div>')
        ->and(compiled("  {$option} ")['markup'])->toBe($option);
});

it('takes the markup of a callable or of a SuggestTemplate, with the fields it reads', function () {
    $class = new class implements SuggestTemplate
    {
        public function markup(SuggestSource $source, SuggestDefinition $definition, Hit $hit): string
        {
            return "<i>{$source->key} {$definition->id}</i>";
        }
    };
    $array = compiled(fn (SuggestSource $source) => ['markup' => "<u>{$source->key}</u>", 'fields' => ['post_date']]);

    expect(compiled($class)['markup'])->toBe(WRAPPED.'<i>posts search</i></div>')
        ->and(compiled(fn (SuggestSource $source, SuggestDefinition $definition, Hit $hit) => '<s'.$hit->text('date').'></s>')['markup'])->toContain('<s data-wp-text="context.hit.date"></s>')
        ->and($array['markup'])->toBe(WRAPPED.'<u>posts</u></div>')
        ->and($array['fields'])->toContain('post_date');
});

it('falls back to the default when a template gives nothing', function (mixed $given) {
    $compiled = compiled(fn () => $given);

    expect($compiled['markup'])->toBe(Templates::default())
        ->and($compiled['fields'])->not->toContain('post_date');
})->with([
    'an empty string' => ['  '],
    'nothing' => [null],
    'an array without markup' => [['fields' => ['post_date']]],
    'an array with empty markup' => [['markup' => ' ', 'fields' => ['post_date']]],
]);

it('falls back to the default and logs when a template throws', function () {
    captureErrorLog();
    $compiled = compiled(fn () => throw new \RuntimeException('boom'));

    expect($compiled['markup'])->toBe(Templates::default())
        ->and(errorLog())->toContain('the suggest "search", source "posts": the template failed (boom)');
});

it('hands a JavaScript template its name and no markup', function () {
    captureErrorLog();
    expect(compiled('js:my-hit_2'))->toMatchArray(['markup' => '', 'js' => 'my-hit_2'])
        ->and(errorLog())->toBe('');
});

it('refuses a JavaScript template name that is not one', function (string $name) {
    captureErrorLog();
    $compiled = compiled("js:{$name}");

    expect($compiled['js'])->toBeNull()
        ->and($compiled['markup'])->toBe(Templates::default())
        ->and(errorLog())->toContain('is not a name for a JavaScript template');
})->with(['a"b', 'a.b', '<x>']);

it('renders a Blade template: bindings printed raw, values escaped', function () {
    $GLOBALS['filters']['meiliscout/listings/blade'] = bladeFactory(['hit' => '<b{{ $hit->text(\'title\') }} title="{{ $source->label }}">{{ $source->key }} {{ $suggest->id }}</b>']);

    expect(compiled('blade:hit', ['label' => '"><x>'])['markup'])->toBe(WRAPPED.'<b data-wp-text="context.hit.title" title="&quot;&gt;&lt;x&gt;">posts search</b></div>');
});

it('renders a Twig template: bindings printed raw, values escaped', function () {
    $GLOBALS['filters']['meiliscout/listings/twig'] = new Environment(new ArrayLoader(['hit' => '<b{{ hit.text(\'title\') }} title="{{ source.label }}">{{ source.key }} {{ suggest.id }}</b>']), ['autoescape' => 'html']);

    expect(compiled('twig:hit', ['label' => '"><x>'])['markup'])->toBe(WRAPPED.'<b data-wp-text="context.hit.title" title="&quot;&gt;&lt;x&gt;">posts search</b></div>');
});

it('says when the site has no engine for the template', function (string $template, string $engine) {
    captureErrorLog();
    expect(compiled($template)['markup'])->toBe(Templates::default())
        ->and(errorLog())->toContain("draws its suggestions with {$engine}, which this site does not have");
})->with([['blade:hit', 'Blade'], ['twig:hit', 'Twig']]);

it('loads a template part of the theme with the hit, the source and the field', function () {
    wpStub('locate_template', fn (string $name): string => "/theme/{$name}");
    wpStub('load_template', function (string $file, bool $once, array $args): void {
        echo "<em{$args['hit']->text('title')}>{$args['source']->key} {$args['suggest']->id}</em>";
    });

    expect(compiled('parts/hit')['markup'])->toBe(WRAPPED.'<em data-wp-text="context.hit.title">posts search</em></div>')
        ->and(wpCalls('locate_template'))->toBe([['parts/hit.php']]);
});

it('says when the theme has no such part', function () {
    captureErrorLog();
    expect(compiled('parts/hit')['markup'])->toBe(Templates::default())
        ->and(errorLog())->toContain('the template part "parts/hit" is not in the theme');
});

it('lets a filter change the compiled template', function () {
    $GLOBALS['filters']['meiliscout/suggest/template'] = ['markup' => 'M', 'fields' => [3 => 'a'], 'js' => 'n'];

    expect(compiled(null))->toBe(['markup' => 'M', 'fields' => ['a'], 'js' => 'n']);

    $GLOBALS['filters']['meiliscout/suggest/template'] = ['markup' => 'M', 'fields' => [], 'js' => 4];

    expect(compiled(null)['js'])->toBeNull();
});

it('keeps its own template when a filter returns something else', function (mixed $filtered) {
    $GLOBALS['filters']['meiliscout/suggest/template'] = $filtered;

    expect(compiled(null)['markup'])->toBe(Templates::default());
})->with([['x'], [['markup' => 'M']], [['markup' => 3, 'fields' => []]]]);
