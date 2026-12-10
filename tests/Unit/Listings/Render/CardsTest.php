<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Render;

use Pollora\MeiliScout\Listings\Definition\ListingDefinition;
use Pollora\MeiliScout\Listings\Render\CardRenderer;
use Pollora\MeiliScout\Listings\Render\Cards;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require_once __DIR__.'/support.php';

beforeEach(function () {
    renderWorld();
    wpStub('get_the_title', fn (\WP_Post $post): string => $post->post_title);
    wpStub('get_the_date', fn (string $format): string => $format === 'c' ? '2026-03-01T10:00:00+00:00' : '1 March 2026');
    wpStub('get_the_excerpt', fn (\WP_Post $post): string => $post->post_excerpt);
});
afterEach(fn () => renderCleanup());

function post(): \WP_Post
{
    return new \WP_Post(7, 'post', HOSTILE, post_excerpt: 'Excerpt');
}

function cardOf(mixed $card, string $id = 'projects'): string
{
    return Cards::render(post(), definition(['card' => $card], $id));
}

it('accepts a card in one of its forms only', function (mixed $card, bool $valid) {
    expect(Cards::isValid($card))->toBe($valid);
})->with([
    'none' => [null, true],
    'a closure' => [fn () => '', true],
    'a part name' => ['parts/card', true],
    'an empty name' => ['', false],
    'a number' => [3, false],
    'an object' => [new \stdClass, false],
    'a renderer' => [new class implements CardRenderer
    {
        public function render(\WP_Post $post, ListingDefinition $definition): string
        {
            return '';
        }
    }, true],
]);

it('lets a renderer or a callable draw the card', function () {
    $renderer = new class implements CardRenderer
    {
        public function render(\WP_Post $post, ListingDefinition $definition): string
        {
            return "renderer {$post->ID} {$definition->id}";
        }
    };

    expect(cardOf($renderer))->toBe('renderer 7 projects')
        ->and(cardOf(fn (\WP_Post $post, ListingDefinition $definition): string => "callable {$post->ID} {$definition->id}"))->toBe('callable 7 projects');
});

it('writes a default card, its title, date and permalink escaped, its excerpt through wp_kses_post', function () {
    wpStub('esc_url', fn (string $url): string => 'URL['.$url.']');
    wpStub('wp_kses_post', fn (string $html): string => 'KSES['.$html.']');

    $html = cardOf(null);

    expect($html)->toContain('<a href="URL[https://example.test/?p=7]">'.ESCAPED.'</a>')
        ->toContain('<time datetime="2026-03-01T10:00:00+00:00">1 March 2026</time>')
        ->toContain('<div class="meiliscout-card__excerpt">KSES[<p>Excerpt</p>]</div>')
        ->not->toContain('<img')
        ->and(wpCalls('locate_template'))->toBe([['meiliscout/card.php']]);
});

it('loads the theme\'s template part with the post', function (mixed $card, string $file) {
    wpStub('locate_template', fn (string $name): string => '/theme/'.$name);
    wpStub('load_template', function (string $template, bool $once, array $args): void {
        echo "part {$args['post']->ID}";
    });

    expect(cardOf($card))->toBe('part 7')
        ->and(wpCalls('locate_template'))->toBe([[$file]])
        ->and(wpCalls('load_template')[0][1])->toBeFalse();
})->with(['named' => ['parts/project', 'parts/project.php'], 'the conventional one' => [null, 'meiliscout/card.php']]);

it('filters the card, with the post and the listing', function () {
    $GLOBALS['filters']['meiliscout/listings/card'] = 'filtered';

    expect(cardOf(null))->toBe('filtered');
});

it('renders a Blade card, which escapes what it prints', function () {
    $GLOBALS['filters']['meiliscout/listings/blade'] = bladeFactory(['card' => '<h3>{{ $post->post_title }}</h3>{{ $listing->id }}']);

    expect(cardOf('blade:card'))->toBe('<h3>'.ESCAPED.'</h3>projects');
});

it('renders a Twig card with the environment the site gives', function () {
    $GLOBALS['filters']['meiliscout/listings/twig'] = new Environment(new ArrayLoader(['card.twig' => '<h3>{{ post.post_title }}</h3>{{ listing.id }}']), ['autoescape' => 'html']);

    expect(cardOf('twig:card.twig'))->toBe('<h3>'.ESCAPED.'</h3>projects');
});

it('falls back to the default card when the site has no engine, and says so once', function (string $card, string $engine) {
    captureErrorLog();
    $id = 'missing-'.strtolower($engine);

    expect(cardOf($card, $id))->toContain('class="meiliscout-card"')
        ->and(cardOf($card, $id))->toContain('class="meiliscout-card"')
        ->and(substr_count(errorLog(), "the listing \"{$id}\" renders its cards with {$engine}, which this site does not have"))->toBe(1);
})->with([['blade:card', 'Blade'], ['twig:card', 'Twig']]);
