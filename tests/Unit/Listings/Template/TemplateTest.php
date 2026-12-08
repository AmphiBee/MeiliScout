<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Template;

use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Pollora\MeiliScout\Listings\Template\Blade;
use Pollora\MeiliScout\Listings\Template\Engines;
use Pollora\MeiliScout\Listings\Template\TwigExtension;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\bladeFactory;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\listingResult;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\ranListing;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

use Twig\Environment;
use Twig\Loader\ArrayLoader;

require_once dirname(__DIR__).'/Render/support.php';
require_once dirname(__DIR__, 4).'/src/Listings/functions.php';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

function twig(string $source): Environment
{
    $twig = new Environment(new ArrayLoader(['t' => $source]), ['autoescape' => 'html']);
    TwigExtension::addTo($twig);

    return $twig;
}

it('takes the Blade factory the site gives, and nothing else', function () {
    expect(Engines::blade())->toBeNull();

    $GLOBALS['filters']['meiliscout/listings/blade'] = new \stdClass;
    expect(Engines::blade())->toBeNull();

    $GLOBALS['filters']['meiliscout/listings/blade'] = $factory = bladeFactory([]);
    expect(Engines::blade())->toBe($factory);
});

it('has no Twig without an environment or Timber', function () {
    expect(Engines::twig('t', []))->toBeNull();
});

it('registers the Blade components under the meiliscout namespace', function () {
    $compiler = new BladeCompiler(new Filesystem, sys_get_temp_dir());
    $factory = bladeFactory([]);
    $container = new Container;
    $container->instance(Factory::class, $factory);
    $previous = Container::getInstance();
    Container::setInstance($container);

    try {
        Blade::register($compiler);
    } finally {
        Container::setInstance($previous);
    }

    expect($compiler->getAnonymousComponentPaths())->toHaveCount(1)
        ->and($compiler->getAnonymousComponentPaths()[0]['path'])->toBe(Blade::path())
        ->and($compiler->getAnonymousComponentPaths()[0]['prefix'])->toBe('meiliscout')
        ->and(is_file(Blade::path().'/listing.blade.php'))->toBeTrue();
});

it('adds its functions to a Twig environment once, and leaves anything else alone', function () {
    $twig = twig('');

    expect(TwigExtension::addTo($twig))->toBe($twig)
        ->and($twig->hasExtension(TwigExtension::class))->toBeTrue()
        ->and(TwigExtension::addTo(null))->toBeNull()
        ->and(TwigExtension::addTo('x'))->toBe('x');
});

it('prints the listing and its parts as HTML, not escaped again', function (string $call, string $expected) {
    ranListing(listingResult());

    expect(twig("{{ {$call} }}")->render('t'))->toContain($expected)->not->toContain('&lt;');
})->with([
    ["meiliscout_listing('projects')", '<div id="meiliscout-listing-projects" class="meiliscout-listing alignwide"'],
    ["meiliscout_listing('projects', {search: false})", 'meiliscout-listing__filters'],
    ["meiliscout_listing_part('projects', 'sort')", '<select class="meiliscout-sort__select"'],
    ["meiliscout_listing_part('projects', 'facet', {facet: 'color'})", 'data-facet="color"'],
    ["meiliscout_facet('projects', 'price')", 'data-facet="price"'],
    ["meiliscout_active_filters('projects')", 'data-meiliscout-part="active"'],
    ["meiliscout_listing_results('projects')", 'data-meiliscout-part="results"'],
    ["meiliscout_pagination('projects')", 'data-meiliscout-part="pagination"'],
]);

it('shows an administrator a listing that does not exist, its name escaped once', function () {
    $GLOBALS['capabilities'] = ['manage_options'];

    expect(twig("{{ meiliscout_listing('<b>') }}")->render('t'))
        ->toBe('<div class="meiliscout-listing-error" role="alert">MeiliScout: no listing &quot;&lt;b&gt;&quot; is declared.</div>');
});

it('hooks Blade on init and Twig on Timber\'s environment', function () {
    $GLOBALS['actions'] = [];

    Blade::boot();
    TwigExtension::boot();

    expect($GLOBALS['actions'])->toBe(['init' => [['callback' => [Blade::class, 'registerApplication'], 'priority' => 1]]])
        ->and(wpCalls('add_filter'))->toBe([['timber/twig', [TwigExtension::class, 'addTo']]]);
});
