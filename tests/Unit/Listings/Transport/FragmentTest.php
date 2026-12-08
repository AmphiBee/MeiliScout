<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Transport;

use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Listings;
use Pollora\MeiliScout\Listings\Transport\RestController;
use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\keyRoutes;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;

require_once dirname(__DIR__).'/wordpress.php';
require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';
require_once __DIR__.'/headers.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_rewrite'] = new \WP_Rewrite;
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test';
    $GLOBALS['wp_locale'] = (object) ['month' => [], 'month_abbrev' => [], 'weekday' => [], 'weekday_abbrev' => [], 'meridiem' => []];

    wpStub('get_permalink', 'https://example.test/news/');
    wpStub('rest_url', fn (string $path) => 'https://example.test/wp-json/'.$path);
    wpStub('wp_interactivity_data_wp_context', '');
    wpStub('wp_interactivity_state', []);
    wpStub('wp_interactivity_process_directives', fn (string $html) => '<!--processed-->'.$html);
    wpStub('get_bloginfo', 'Example');
    wpStub('get_the_title', 'News &amp; <events>');

    (new FakeMeili(['POST /multi-search' => ['results' => [['hits' => [], 'estimatedTotalHits' => 30], ['hits' => []]]]] + keyRoutes()))->install();
});

afterEach(function () {
    DefinitionRegistry::reset();
    Listings::forget();
    forgetClients();
    $GLOBALS['listings_wordpress'] = false;
    $GLOBALS['posts'] = [];
    unset($GLOBALS['wp_rewrite'], $GLOBALS['wp_locale']);
    leaveSite();
});

function newsListing(array $args = []): void
{
    DefinitionRegistry::declare('news', $args + ['post_types' => ['post'], 'route' => ['page' => 12], 'transport' => 'client', 'client_card' => '<h2></h2>']);
}

/**
 * The document the endpoint serves in place of JSON, and the headers it sends.
 *
 * @return array{html: string, headers: list<string>, served: mixed}
 */
function served(array $params): array
{
    $response = RestController::fragment(new \WP_REST_Request($params));
    expect($response)->toBeInstanceOf(\WP_REST_Response::class)->and($response->get_data())->toBeNull();

    $filters = array_values(array_filter(wpCalls('add_filter'), fn (array $call) => $call[0] === 'rest_pre_serve_request'));
    expect($filters)->toHaveCount(1);

    ob_start();
    $served = $filters[0][1](false);
    $html = (string) ob_get_clean();

    return ['html' => $html, 'headers' => array_column(wpCalls('transport_header'), 0), 'served' => $served];
}

it('serves the listing as an HTML document, with the URL the router reads', function () {
    newsListing();

    $served = served(['id' => 'news', 'url' => '/news/page/2/']);

    expect($served['served'])->toBeTrue()
        ->and($served['headers'])->toBe(['Content-Type: text/html; charset=UTF-8', 'Cache-Control: public, max-age=60'])
        ->and($served['html'])->toStartWith('<!doctype html><html><head><title>')
        ->and($served['html'])->toContain('<script type="application/json" id="wp-script-module-data-@wordpress/interactivity">{"state":{"core/router":{"url":"https://example.test/news/page/2/"}}}</script></head><body><!--processed-->')
        ->and($served['html'])->toEndWith('</body></html>');
});

it('keeps a personalised listing out of shared caches', function () {
    newsListing(['personalised' => true]);

    expect(served(['id' => 'news', 'url' => '/news/'])['headers'])->toContain('Cache-Control: private, no-store')
        ->not->toContain('Cache-Control: public, max-age=60');
});

it('titles the page as WordPress would, escaped', function (string $url, string $title) {
    newsListing();

    expect(served(['id' => 'news', 'url' => $url])['html'])->toContain("<title>{$title}</title>");
})->with([
    'the first page' => ['/news/', 'News &amp; &lt;events&gt; - Example'],
    'a later page' => ['/news/page/3/', 'News &amp; &lt;events&gt; - Page 3 - Example'],
]);

it('titles an archive with its post type', function () {
    newsListing(['route' => ['archive' => 'post']]);
    wpStub('get_post_type_archive_link', 'https://example.test/blog/');
    wpStub('get_post_type_object', (object) ['labels' => (object) ['name' => 'Articles']]);

    expect(served(['id' => 'news', 'url' => '/blog/'])['html'])->toContain('<title>Articles - Example</title>');
});

it('takes the address of an unrouted listing from the path, without its page, and writes no title', function () {
    newsListing(['route' => []]);

    $html = served(['id' => 'news', 'url' => 'https://elsewhere.example.test/blog/page/4/'])['html'];

    expect($html)->not->toContain('<title>')
        ->and($html)->toContain('"url":"https://example.test/blog/page/4/"');
});

it('renders a block listing by rendering its block again', function () {
    DefinitionRegistry::declare('block-abc', ['post_types' => ['post'], 'transport' => 'client', 'client_card' => '<h2></h2>']);
    $GLOBALS['wp_options']['meiliscout/block_listings'] = ['block-abc' => ['post' => 7, 'args' => []]];
    $GLOBALS['posts'][7] = new \WP_Post(7, post_content: '<!-- wp:meiliscout/listing /-->');
    $block = ['blockName' => 'meiliscout/listing', 'attrs' => ['listingId' => 'abc'], 'innerBlocks' => []];
    wpStub('parse_blocks', [$block]);
    wpStub('render_block', '<div>the block again</div>');

    $html = served(['id' => 'block-abc', 'url' => '/page/'])['html'];

    expect($html)->toContain('<body><div>the block again</div></body>')
        ->and(wpCalls('render_block'))->toBe([[$block]])
        ->and(wpCalls('wp_interactivity_process_directives'))->toBe([]);
});

it('answers 404 for a listing that is not declared or cannot be served', function (string $id) {
    DefinitionRegistry::declare('broken', ['post_types' => ['unindexed']]);

    foreach ([RestController::fragment(...), RestController::token(...)] as $endpoint) {
        $response = $endpoint(new \WP_REST_Request(['id' => $id, 'url' => '/news/']));

        expect($response)->toBeInstanceOf(\WP_Error::class)
            ->and($response->get_error_code())->toBe('meiliscout_unknown_listing')
            ->and($response->get_error_data())->toBe(['status' => 404]);
    }
})->with(['unknown', 'broken']);

it('refuses a URL that is not a path of the site', function (string $url) {
    newsListing();

    $response = RestController::fragment(new \WP_REST_Request(['id' => 'news', 'url' => $url]));

    expect($response->get_error_code())->toBe('meiliscout_bad_url')
        ->and($response->get_error_data())->toBe(['status' => 400])
        ->and(wpCalls('add_filter'))->toBe([]);
})->with(['', 'news/', 'https://example.test', 'https://example.test//other.example.test/', 'javascript:alert(1)']);
