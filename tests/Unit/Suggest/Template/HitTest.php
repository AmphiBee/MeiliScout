<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Template;

use Illuminate\Contracts\Support\Htmlable;
use Pollora\MeiliScout\Suggest\Template\Hit;
use Pollora\MeiliScout\Suggest\Template\HtmlableAttributes;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

require_once dirname(__DIR__, 2).'/Listings/Render/support.php';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

it('writes the bindings of a suggestion, never its data', function (\Closure $binding, string $html) {
    expect((string) $binding(new Hit))->toBe($html);
})->with([
    'the option' => [fn (Hit $hit) => $hit->option(), ' role="option" tabindex="-1" data-wp-bind--id="context.hit.optionId" data-wp-bind--aria-selected="state.selected" data-wp-class--is-active="state.active"'],
    'the address' => [fn (Hit $hit) => $hit->href(), ' data-wp-bind--href="context.hit.url"'],
    'another address' => [fn (Hit $hit) => $hit->href('doc.link'), ' data-wp-bind--href="context.hit.doc.link"'],
    'a text' => [fn (Hit $hit) => $hit->text('metas._price'), ' data-wp-text="context.hit.metas._price"'],
    'an attribute' => [fn (Hit $hit) => $hit->attr('data-date', 'date'), ' data-wp-bind--data-date="context.hit.date"'],
    'shown with a value' => [fn (Hit $hit) => $hit->show('image'), ' data-wp-bind--hidden="!context.hit.image"'],
    'hidden with a value' => [fn (Hit $hit) => $hit->hide('count'), ' data-wp-bind--hidden="context.hit.count"'],
    'a class' => [fn (Hit $hit) => $hit->toggle('has-Image_2', 'image'), ' data-wp-class--has-Image_2="context.hit.image"'],
]);

it('refuses to bind an event handler or anything but an attribute name', function (string $attribute) {
    expect(fn () => (new Hit)->attr($attribute, 'url'))->toThrow(\InvalidArgumentException::class, 'is not an attribute a template may bind');
})->with(['onclick', 'onerror', 'ONCLICK', 'src="x" onload', 'a b', '', '1a']);

it('refuses a class that could leave its attribute', function (string $class) {
    expect(fn () => (new Hit)->toggle($class, 'url'))->toThrow(\InvalidArgumentException::class, 'is not a class a template may toggle');
})->with(['a b', 'a"b', '', '1a']);

it('refuses a field a suggestion does not hold', function (string $method, string $field) {
    expect(fn () => (new Hit)->{$method}($field))->toThrow(\InvalidArgumentException::class, "a suggestion has no \"{$field}\"");
})->with(['text', 'show', 'hide'])->with(['content', 'metas.', 'doc.a"b', 'other.key', 'x.metas.a']);

it('draws the title part by part, its class escaped', function () {
    expect((string) (new Hit)->title('a"><script>'))
        ->toStartWith('<span class="a&quot;&gt;&lt;script&gt;"><template data-wp-each--part="context.hit.titleParts"')
        ->toContain('data-wp-text="context.part.text" data-wp-class--meiliscout-suggest__match="context.part.match"')
        ->and((string) (new Hit)->title())->toStartWith('<span class="meiliscout-suggest__title">');
});

it('hands out HTML Blade prints as it is, or what the engine wraps it in', function () {
    $out = (new Hit)->text('title');

    expect($out)->toBeInstanceOf(HtmlableAttributes::class)->toBeInstanceOf(Htmlable::class)
        ->and($out->toHtml())->toBe(' data-wp-text="context.hit.title"')
        ->and((new Hit(fn (string $html): array => [$html]))->text('title'))->toBe([' data-wp-text="context.hit.title"']);
});
