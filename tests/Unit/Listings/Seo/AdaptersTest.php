<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Seo;

use Pollora\MeiliScout\Listings\Seo\Adapters\Adapters;
use Pollora\MeiliScout\Listings\Seo\Adapters\AioseoAdapter;
use Pollora\MeiliScout\Listings\Seo\Adapters\CoreAdapter;
use Pollora\MeiliScout\Listings\Seo\Adapters\RankMathAdapter;
use Pollora\MeiliScout\Listings\Seo\Adapters\SeoPressAdapter;
use Pollora\MeiliScout\Listings\Seo\Adapters\YoastAdapter;

use function Pollora\MeiliScout\Tests\SeoArea\current;
use function Pollora\MeiliScout\Tests\SeoArea\filterAdded;
use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\printed;
use function Pollora\MeiliScout\Tests\SeoArea\restore;
use function Pollora\MeiliScout\Tests\SeoArea\result;
use function Pollora\MeiliScout\Tests\SeoArea\view;

use const Pollora\MeiliScout\Tests\SeoArea\BASE;

require_once __DIR__.'/support.php';

const CRUMBS = [['name' => 'News', 'url' => BASE.'in-news/']];

/**
 * @return array<string, int> Priorities, by hook
 */
function hooked(): array
{
    return array_column(array_map(fn (array $call): array => [$call[0], $call[2]], wpCalls('add_filter')), 1, 0);
}

function ruled(): void
{
    current(view(['title' => 'Rule title', 'description' => 'Rule "description"', 'crumbs' => CRUMBS]));
}

beforeEach(fn () => isolate());
afterEach(fn () => restore());

it('speaks to WordPress when no SEO plugin runs', function () {
    expect(Adapters::current())->toBeInstanceOf(CoreAdapter::class)
        ->and(Adapters::current()->name())->toBe('WordPress');
});

it('lets a filter choose the adapter, an adapter only', function (string $filtered, string $name) {
    $GLOBALS['filters']['meiliscout/listings/seo_adapter'] = class_exists($filtered) ? new $filtered : $filtered;

    expect(Adapters::current()->name())->toBe($name);
})->with([
    'an adapter' => [YoastAdapter::class, 'Yoast SEO'],
    'anything else' => ['yoast', 'WordPress'],
]);

it('sees no plugin that is not there, and names each', function (string $class, string $name) {
    expect($class::active())->toBeFalse()
        ->and((new $class)->name())->toBe($name);
})->with([
    [YoastAdapter::class, 'Yoast SEO'],
    [RankMathAdapter::class, 'Rank Math'],
    [SeoPressAdapter::class, 'SEOPress'],
    [AioseoAdapter::class, 'All in One SEO'],
]);

it('hooks WordPress\'s own filters, and takes away the links to adjacent posts', function () {
    (new CoreAdapter)->hook();

    expect(hooked())->toBe(['wp_robots' => 20, 'get_canonical_url' => 20, 'pre_get_document_title' => 20])
        ->and(wpCalls('remove_action'))->toBe([['wp_head', 'adjacent_posts_rel_link_wp_head']])
        ->and($GLOBALS['actions']['wp_head'][0]['priority'])->toBe(2);
});

it('replaces WordPress\'s robots with the view\'s', function (array $with, array $expected) {
    current(view($with));

    expect((new CoreAdapter)->robots(['noindex' => true, 'nofollow' => true, 'max-image-preview' => 'large']))->toBe($expected);
})->with([
    'indexable' => [[], ['index' => true, 'follow' => true, 'max-image-preview' => 'large']],
    'not indexable' => [['indexable' => false], ['noindex' => true, 'follow' => true, 'max-image-preview' => 'large']],
    'a closed site' => [['blogPublic' => false], ['noindex' => true, 'nofollow' => true, 'max-image-preview' => 'large']],
]);

it('gives WordPress the view\'s canonical and title, and leaves them without a view', function () {
    $adapter = new CoreAdapter;

    expect($adapter->canonical('https://example.test/x/'))->toBe('https://example.test/x/')
        ->and($adapter->title('Theirs'))->toBe('Theirs')
        ->and($adapter->robots(['index' => true]))->toBe(['index' => true]);

    ruled();

    expect($adapter->canonical('https://example.test/x/'))->toBe(BASE.'page/2/')
        ->and($adapter->title('Theirs'))->toBe('Rule title');

    current(view(['indexable' => false, 'canonical' => null]));

    expect($adapter->canonical('https://example.test/x/'))->toBe('')
        ->and($adapter->title('Theirs'))->toBe('Theirs');
});

it('prints the canonical of an archive, the adjacent pages, the description and the structured data', function () {
    current(view(['description' => 'Say "hi"']), result(listing('projects'), hits: [['url' => 'https://example.test/</script>']]));

    $head = printed(fn () => (new CoreAdapter)->head());

    expect($head)->toContain(
        '<link rel="canonical" href="'.BASE.'page/2/" />',
        '<link rel="prev" href="'.BASE.'" />',
        '<link rel="next" href="'.BASE.'page/3/" />',
        '<meta name="description" content="Say &quot;hi&quot;" />',
        '<script type="application/ld+json" class="meiliscout-schema">{"@context":"https://schema.org","@graph":[{"@type":"ItemList"',
    )
        // Nothing in the data can end the script
        ->and(substr_count($head, '</script>'))->toBe(1)
        ->and($head)->toContain('https://example.test/'.chr(92).'u003C/script'.chr(92).'u003E');
});

it('leaves the canonical of a singular page to WordPress', function () {
    current(view());
    wpStub('is_singular', true);

    expect(printed(fn () => (new CoreAdapter)->head()))->not->toContain('rel="canonical"');
});

it('prints neither canonical, links nor data for a view that is not indexed', function () {
    current(view(['indexable' => false, 'canonical' => null, 'prev' => null, 'next' => null]));

    expect(printed(fn () => (new CoreAdapter)->head()))->toBe('');
});

it('prints nothing without a view', function () {
    expect(printed(function () {
        (new CoreAdapter)->head();
        (new CoreAdapter)->printStructuredData();
        (new RankMathAdapter)->printRelLinks();
    }))->toBe('');
});

it('joins the view\'s list to a plugin\'s graph, without a second breadcrumb', function () {
    $adapter = new YoastAdapter;
    $theirs = [['@type' => 'WebPage']];

    expect($adapter->joinGraph($theirs))->toBe($theirs);

    current(view());

    expect(array_column($adapter->joinGraph($theirs), '@type'))->toBe(['WebPage', 'ItemList']);
});

it('hooks each plugin\'s filters', function (string $class, array $hooks) {
    (new $class)->hook();

    expect(hooked())->toBe($hooks);
})->with([
    'Yoast' => [YoastAdapter::class, [
        'wpseo_robots' => 20, 'wpseo_canonical' => 20, 'wpseo_frontend_presentation' => 20, 'wpseo_opengraph_url' => 20,
        'wpseo_title' => 20, 'wpseo_opengraph_title' => 20, 'wpseo_metadesc' => 20, 'wpseo_opengraph_desc' => 20,
        'wpseo_schema_graph' => 20, 'wpseo_breadcrumb_links' => 20,
    ]],
    'Rank Math' => [RankMathAdapter::class, [
        'rank_math/frontend/robots' => 20, 'rank_math/frontend/canonical' => 20, 'rank_math/frontend/disable_adjacent_rel_links' => 20,
        'rank_math/frontend/title' => 20, 'rank_math/frontend/description' => 20, 'rank_math/opengraph/facebook/og_url' => 20,
        'rank_math/opengraph/facebook/og_title' => 20, 'rank_math/opengraph/facebook/og_description' => 20,
        'rank_math/json_ld' => 100, 'rank_math/frontend/breadcrumb/items' => 20,
    ]],
    'SEOPress' => [SeoPressAdapter::class, [
        'seopress_titles_noindex_bypass' => 20, 'seopress_titles_nofollow' => 20, 'seopress_titles_canonical' => 20,
        'seopress_titles_paged_rel' => 20, 'seopress_titles_title' => 20, 'seopress_titles_desc' => 20,
        'seopress_social_og_url' => 20, 'seopress_social_og_title' => 20, 'seopress_social_og_desc' => 20,
    ]],
    'All in One SEO' => [AioseoAdapter::class, [
        'aioseo_robots_meta' => 20, 'aioseo_canonical_url' => 20, 'aioseo_prev_link' => 20, 'aioseo_next_link' => 20,
        'aioseo_title' => 20, 'aioseo_description' => 20, 'aioseo_facebook_tags' => 20, 'aioseo_schema_output' => 20,
        'aioseo_breadcrumbs_trail' => 20,
    ]],
]);

it('gives each plugin the rule\'s title and description, and keeps its own without them', function (string $class, string $hook, string $ours) {
    (new $class)->hook();
    $filter = filterAdded($hook);

    expect($filter('Theirs'))->toBe('Theirs');

    current(view());
    expect($filter('Theirs'))->toBe('Theirs');

    ruled();
    expect($filter('Theirs'))->toBe($ours);
})->with([
    [YoastAdapter::class, 'wpseo_title', 'Rule title'],
    [YoastAdapter::class, 'wpseo_opengraph_title', 'Rule title'],
    [YoastAdapter::class, 'wpseo_metadesc', 'Rule "description"'],
    [YoastAdapter::class, 'wpseo_opengraph_desc', 'Rule "description"'],
    [RankMathAdapter::class, 'rank_math/frontend/title', 'Rule title'],
    [RankMathAdapter::class, 'rank_math/frontend/description', 'Rule "description"'],
    [RankMathAdapter::class, 'rank_math/opengraph/facebook/og_title', 'Rule title'],
    [RankMathAdapter::class, 'rank_math/opengraph/facebook/og_description', 'Rule "description"'],
    [SeoPressAdapter::class, 'seopress_titles_title', 'Rule title'],
    [SeoPressAdapter::class, 'seopress_titles_desc', 'Rule "description"'],
    [SeoPressAdapter::class, 'seopress_social_og_title', '<meta property="og:title" content="Rule title">'."\n"],
    [SeoPressAdapter::class, 'seopress_social_og_desc', '<meta property="og:description" content="Rule &quot;description&quot;">'."\n"],
    [AioseoAdapter::class, 'aioseo_title', 'Rule title'],
    [AioseoAdapter::class, 'aioseo_description', 'Rule "description"'],
]);

it('gives All in One SEO the adjacent pages, none when the view has none', function () {
    (new AioseoAdapter)->hook();
    [$prev, $next] = [filterAdded('aioseo_prev_link'), filterAdded('aioseo_next_link')];

    expect([$prev('p'), $next('n')])->toBe(['p', 'n']);

    current(view());
    expect([$prev('p'), $next('n')])->toBe([BASE, BASE.'page/3/']);

    current(view(['prev' => null, 'next' => null]));
    expect([$prev('p'), $next('n')])->toBe(['', '']);
});

it('puts the adjacent pages on Yoast\'s presentation', function () {
    $adapter = new YoastAdapter;
    $presentation = (object) ['rel_prev' => 'p', 'rel_next' => 'n'];

    expect((array) $adapter->presentation($presentation))->toBe(['rel_prev' => 'p', 'rel_next' => 'n']);

    current(view(['next' => null]));

    expect((array) $adapter->presentation($presentation))->toBe(['rel_prev' => BASE, 'rel_next' => '']);
});

it('gives Yoast and Rank Math the view\'s canonical, URL and robots', function (string $class) {
    $adapter = new $class;

    expect($adapter->canonical('theirs'))->toBe('theirs')
        ->and($adapter->url('theirs'))->toBe('theirs');

    current(view());
    expect($adapter->canonical('theirs'))->toBe(BASE.'page/2/')
        ->and($adapter->url('theirs'))->toBe(BASE.'page/2/');

    current(view(['indexable' => false, 'canonical' => null]));
    expect($adapter->canonical('theirs'))->toBeFalse();
})->with([YoastAdapter::class, RankMathAdapter::class]);

it('leaves robots it cannot read', function (string $class, mixed $robots) {
    current(view());

    expect((new $class)->robots($robots))->toBe($robots);
})->with([
    'Yoast, a list' => [YoastAdapter::class, ['index']],
    'Rank Math, a string' => [RankMathAdapter::class, 'index'],
    'All in One SEO, a string' => [AioseoAdapter::class, 'index'],
]);

it('leaves Rank Math\'s and All in One SEO\'s robots without a view', function (string $class) {
    expect((new $class)->robots(['a' => 'b']))->toBe(['a' => 'b']);
})->with([RankMathAdapter::class, AioseoAdapter::class]);

it('leaves SEOPress\'s noindex and nofollow without a view', function () {
    expect((new SeoPressAdapter)->noindex('yes'))->toBe('yes')
        ->and((new SeoPressAdapter)->nofollow('yes'))->toBe('yes');
});

it('adds the facets of the path to a plugin\'s breadcrumb', function (string $class, array $theirs, array $added) {
    $adapter = new $class;

    expect($adapter->breadcrumb($theirs))->toBe($theirs)
        ->and($adapter->breadcrumb('off'))->toBe('off');

    ruled();

    expect($adapter->breadcrumb($theirs))->toBe([...$theirs, $added]);
})->with([
    'Yoast' => [YoastAdapter::class, [['url' => 'https://example.test/', 'text' => 'Home']], ['url' => BASE.'in-news/', 'text' => 'News']],
    'Rank Math' => [RankMathAdapter::class, [['Home', 'https://example.test/']], ['News', BASE.'in-news/', 'hide_in_schema' => false]],
    'All in One SEO' => [AioseoAdapter::class, [['label' => 'Home', 'link' => 'https://example.test/']], ['label' => 'News', 'link' => BASE.'in-news/', 'type' => 'meiliscout_facet', 'subType' => '', 'reference' => null]],
]);

it('links Rank Math\'s current crumb to the listing\'s first page before the facets', function () {
    ruled();

    expect((new RankMathAdapter)->breadcrumb([['Projects', '']])[0])->toBe(['Projects', BASE])
        ->and((new RankMathAdapter)->breadcrumb([]))->toBe([]);
});

it('keys the view\'s pieces in Rank Math\'s data', function () {
    $adapter = new RankMathAdapter;
    current(view());

    expect(array_keys($adapter->jsonLd(['WebPage' => []])))->toBe(['WebPage', 'meiliscout_0'])
        ->and($adapter->jsonLd(false))->toBeFalse();
});

it('prints Rank Math\'s adjacent pages itself', function () {
    current(view(['prev' => null]));

    expect(printed(fn () => (new RankMathAdapter)->printRelLinks()))->toBe('<link rel="next" href="'.BASE.'page/3/" />'."\n");
});

it('writes SEOPress\'s canonical and Open Graph URL as tags', function () {
    $adapter = new SeoPressAdapter;

    expect($adapter->canonical('<theirs>'))->toBe('<theirs>')
        ->and($adapter->ogUrl('<theirs>'))->toBe('<theirs>');

    current(view());
    expect($adapter->canonical('<theirs>'))->toBe('<link rel="canonical" href="'.BASE.'page/2/" />')
        ->and($adapter->ogUrl('<theirs>'))->toBe('<meta property="og:url" content="'.BASE.'page/2/">'."\n");

    current(view(['canonical' => null]));
    expect($adapter->canonical('<theirs>'))->toBe('');
});

it('prints SEOPress\'s adjacent pages and structured data', function () {
    current(view());

    expect(printed(fn () => (new SeoPressAdapter)->head()))->toStartWith('<link rel="prev"')->toContain('"@graph"');
});

it('sets All in One SEO\'s Open Graph tags from the view', function () {
    $adapter = new AioseoAdapter;
    $theirs = ['og:url' => 'u', 'og:title' => 't', 'og:description' => 'd'];

    expect($adapter->facebook($theirs))->toBe($theirs)
        ->and($adapter->canonical('c'))->toBe('c');

    current(view());
    expect($adapter->facebook($theirs))->toBe(['og:url' => BASE.'page/2/', 'og:title' => 't', 'og:description' => 'd']);

    ruled();
    expect($adapter->facebook($theirs))->toBe(['og:url' => BASE.'page/2/', 'og:title' => 'Rule title', 'og:description' => 'Rule "description"'])
        ->and($adapter->facebook(null))->toBeNull()
        ->and($adapter->canonical('c'))->toBe(BASE.'page/2/');
});
