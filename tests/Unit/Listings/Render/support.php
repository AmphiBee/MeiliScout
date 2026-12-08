<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Render;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Pollora\MeiliScout\Fields\FieldRegistry;
use Pollora\MeiliScout\Listings\Blocks\BlockListings;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Definition\ListingDefinition;
use Pollora\MeiliScout\Listings\Language\LanguageAdapter;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Language\NoLanguage;
use Pollora\MeiliScout\Listings\Listings;
use Pollora\MeiliScout\Listings\Query\ListingResult;
use Pollora\MeiliScout\Listings\Seo\SeoPolicy;
use Pollora\MeiliScout\Listings\Seo\SeoView;
use Pollora\MeiliScout\Listings\State\ListingState;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;

require_once dirname(__DIR__).'/wordpress.php';

// What the rendering tests of listings and suggestions share. Everything a test
// writes to a global or a static is undone by renderCleanup().

const BASE = 'https://example.test/projects/';

const HOSTILE = '"><img src=x onerror=alert(1)>\'';

const ESCAPED = '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;&#039;';

const GLOBALS_TOUCHED = ['wp_options', 'capabilities', 'posts', 'wp_locale', 'wp_rewrite', 'logged_in', 'revisions', 'actions', 'wp_version'];

function renderWorld(): void
{
    $saved = [];
    foreach (GLOBALS_TOUCHED as $name) {
        if (array_key_exists($name, $GLOBALS)) {
            $saved[$name] = $GLOBALS[$name];
        }
    }
    $GLOBALS['render_saved'] = ['globals' => $saved, 'get' => $_GET, 'log' => null];

    $GLOBALS['listings_wordpress'] = true;
    // Another test's version of WordPress would turn the listings off
    unset($GLOBALS['wp_version']);
    $GLOBALS['wp_options'] = [
        'meiliscout/indexed_post_types' => ['post', 'page'],
        'meiliscout/indexed_taxonomies' => ['category', 'post_tag'],
        'meiliscout/indexed_meta_keys' => ['color', 'price', 'featured', 'when'],
        'meiliscout/listings_enabled' => true,
        'date_format' => 'j F Y',
    ];
    $GLOBALS['wp_rewrite'] = new \WP_Rewrite;
    $GLOBALS['wp_locale'] = (object) [
        'month' => ['01' => 'January', '02' => 'February', '03' => 'March'],
        'month_abbrev' => ['January' => 'Jan', 'February' => 'Feb', 'March' => 'Mar'],
        'weekday' => ['Sunday', 'Monday'],
        'weekday_abbrev' => ['Sunday' => 'Sun', 'Monday' => 'Mon'],
        'meridiem' => ['am' => 'am', 'pm' => 'pm', 'AM' => 'AM', 'PM' => 'PM'],
    ];
    Languages::use(new NoLanguage);
    // A facet without a label reads the field registry, kept for the whole process
    FieldRegistry::flush(true);

    wpStub('wp_interactivity_process_directives', fn (string $html): string => $html);
    wpStub('wpautop', fn (string $text): string => "<p>{$text}</p>");
    wpStub('locate_template', '');
    wpStub('rest_url', fn (string $path): string => 'https://example.test/wp-json/'.$path);
    wpStub('selected', fn ($a, $b): string => (string) $a === (string) $b ? " selected='selected'" : '');
    wpStub('get_block_wrapper_attributes', fn (array $extra = []): string => 'class="wrapper '.($extra['class'] ?? '').'"');
    wpStub('wp_interactivity_data_wp_context', fn (array $context): string => 'data-wp-context="CONTEXT"');
}

function renderCleanup(): void
{
    if (is_array($log = $GLOBALS['render_saved']['log'])) {
        ini_set('error_log', $log['previous']);
        unlink($log['file']);
    }

    foreach (GLOBALS_TOUCHED as $name) {
        if (array_key_exists($name, $GLOBALS['render_saved']['globals'])) {
            $GLOBALS[$name] = $GLOBALS['render_saved']['globals'][$name];
        } else {
            unset($GLOBALS[$name]);
        }
    }
    $_GET = $GLOBALS['render_saved']['get'];
    $GLOBALS['listings_wordpress'] = false;
    unset($GLOBALS['render_saved']);

    Listings::forget();
    DefinitionRegistry::reset();
    SuggestRegistry::reset();
    Languages::use(null);
    FieldRegistry::flush(true);
    \Closure::bind(fn () => self::$stack = [], null, BlockListings::class)();
}

/**
 * Sends error_log() to a file errorLog() reads. Called from a test's body:
 * PHPUnit sets its own after beforeEach().
 */
function captureErrorLog(): void
{
    $file = (string) tempnam(sys_get_temp_dir(), 'meiliscout-render-log');
    $GLOBALS['render_saved']['log'] = ['previous' => (string) ini_set('error_log', $file), 'file' => $file];
}

function errorLog(): string
{
    return (string) file_get_contents($GLOBALS['render_saved']['log']['file']);
}

/** @return array<string, mixed> */
function listingArgs(array $args = []): array
{
    return $args + [
        'post_types' => ['post'],
        'per_page' => 6,
        'facets' => [
            'category' => ['source' => 'taxonomy:category', 'label' => 'Category'],
            'color' => ['source' => 'meta:color', 'label' => 'Color'],
            'price' => ['source' => 'meta:price', 'type' => 'range', 'label' => 'Price'],
        ],
        'sorts' => [
            'recent' => ['label' => 'Newest', 'orderby' => 'date'],
            'title' => ['label' => 'By title', 'orderby' => 'title', 'order' => 'ASC'],
        ],
    ];
}

function definition(array $args = [], string $id = 'projects'): ListingDefinition
{
    return ListingDefinition::fromArray($id, listingArgs($args));
}

/** A result whose cards come from the documents (no WP_Query), unless a query is given. */
function listingResult(?ListingDefinition $definition = null, ?ListingState $state = null, array $facets = [], ?array $hits = null, int $total = 0, ?\WP_Query $query = null, ?array $template = null): ListingResult
{
    return new ListingResult($definition ?? definition(), $state ?? new ListingState, $query, $facets, $template, null, $hits, $total);
}

/** Gives a result its SEO view, as SeoPolicy::resolve() does for the request's. */
function seoView(ListingResult $result, string $h1 = '', string $intro = '', array $faq = []): void
{
    $view = new SeoView($result->definition->id, BASE, true, null, BASE, BASE, null, null, 1, 1, 0, h1: $h1, intro: $intro, faq: $faq);

    \Closure::bind(fn () => self::$current = [$view, $result], null, SeoPolicy::class)();
}

/** A listing already run for this page, so that rendering asks Meilisearch nothing. */
function ranListing(ListingResult $result, string $base = BASE): ListingResult
{
    seoView($result);
    \Closure::bind(fn () => self::$results[$result->definition->id] = [$result, $base], null, Listings::class)();

    return $result;
}

/** A site in several languages: posts translated by [id][language]. */
function language(string $current, array $posts = [], array $translations = [], string $default = 'en'): LanguageAdapter
{
    return new class($current, $posts, $translations, $default) implements LanguageAdapter
    {
        public function __construct(private string $current, private array $postLanguages, private array $translations, private string $default) {}

        public function current(): string
        {
            return $this->current;
        }

        public function default(): string
        {
            return $this->default;
        }

        public function languages(): array
        {
            return ['en', 'fr'];
        }

        public function locale(string $language): string
        {
            return $language;
        }

        public function post(int $postId, string $language): int
        {
            return $this->translations[$postId][$language] ?? 0;
        }

        public function postLanguage(int $postId): string
        {
            return $this->postLanguages[$postId] ?? '';
        }

        public function termLanguage(\WP_Term $term): string
        {
            return '';
        }

        public function translateTerm(\WP_Term $term, string $language): \WP_Term
        {
            return $term;
        }

        public function findTerm(string $slug, string $taxonomy): ?\WP_Term
        {
            return null;
        }

        public function in(string $language, callable $callback): mixed
        {
            return $callback();
        }

        public function baseArgs(array $args): array
        {
            return $args;
        }

        public function boot(): void {}
    };
}

/**
 * A real Blade view factory over views given as strings.
 *
 * @param  array<string, string>  $views
 */
function bladeFactory(array $views): Factory
{
    $dir = sys_get_temp_dir().'/meiliscout-blade-'.bin2hex(random_bytes(6));
    mkdir($dir.'/cache', 0700, true);
    foreach ($views as $name => $source) {
        file_put_contents("{$dir}/{$name}.blade.php", $source);
    }

    $files = new Filesystem;
    $resolver = new EngineResolver;
    $resolver->register('blade', fn () => new CompilerEngine(new BladeCompiler($files, $dir.'/cache'), $files));
    register_shutdown_function(static fn () => $files->deleteDirectory($dir));

    return new Factory($resolver, new FileViewFinder($files, [$dir]), new Dispatcher);
}
