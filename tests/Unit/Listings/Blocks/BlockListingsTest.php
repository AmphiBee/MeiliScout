<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Blocks;

use Pollora\MeiliScout\Listings\Blocks\BlockListings;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Listings;
use Pollora\MeiliScout\Listings\State\ListingState;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\definition;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\language;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\listingArgs;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\listingResult;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\ranListing;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

require_once dirname(__DIR__).'/Render/support.php';

const OPTION = 'meiliscout/block_listings';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

function block(array $attrs = [], array $inner = []): array
{
    return ['blockName' => 'meiliscout/listing', 'attrs' => $attrs + ['listingId' => 'abc', 'queryId' => 4], 'innerBlocks' => $inner];
}

function wpBlock(array $context): \WP_Block
{
    $block = new \WP_Block;
    $block->context = $context;

    return $block;
}

/** The listing of block "abc", run, and its block being rendered. */
function insideListing(int $page = 1): void
{
    ranListing(listingResult(definition(id: 'block-abc'), new ListingState(page: $page)));
    DefinitionRegistry::declare('block-abc', listingArgs());
    BlockListings::enter(block());
    // enter() declares the block's own definition: the one under test stays
    DefinitionRegistry::declare('block-abc', listingArgs());
}

/** A saved page whose content holds these blocks. */
function savedPost(array $blocks, int $id = 10, string $type = 'page', string $status = 'publish'): \WP_Post
{
    wpStub('has_block', true);
    wpStub('parse_blocks', $blocks);

    return new \WP_Post($id, $type, post_status: $status, post_content: 'content');
}

it('adds its category to the inserter before the theme\'s, once', function () {
    $categories = BlockListings::category([['slug' => 'text'], ['slug' => 'theme']]);

    expect(array_column($categories, 'slug'))->toBe(['text', 'meiliscout', 'theme'])
        ->and(BlockListings::category($categories))->toBe($categories)
        ->and(array_column(BlockListings::category([['slug' => 'text']]), 'slug'))->toBe(['text', 'meiliscout']);
});

it('registers its three blocks, rendered by this class', function () {
    wpStub('plugins_url', fn (string $path): string => "https://example.test/plugin/{$path}");

    BlockListings::registerBlocks();

    $blocks = wpCalls('register_block_type');
    expect(array_map(fn (array $call): string => basename($call[0]), $blocks))->toBe(['listing', 'facet', 'part'])
        ->and(array_column(array_column($blocks, 1), 'render_callback'))->toBe([
            [BlockListings::class, 'renderListing'],
            [BlockListings::class, 'renderFacet'],
            [BlockListings::class, 'renderPart'],
        ])
        ->and(wpCalls('wp_register_script')[0][0])->toBe('meiliscout-listings-editor')
        ->and(wpCalls('wp_register_script')[0][1])->toBe('https://example.test/plugin/build/listings/editor.js')
        ->and(wpCalls('wp_set_script_translations')[0][1])->toBe('meiliscout');
});

it('opens the editor\'s endpoints to those who edit posts only', function (array $capabilities, bool $allowed) {
    $GLOBALS['capabilities'] = $capabilities;

    BlockListings::routes();

    $routes = wpCalls('register_rest_route');
    expect(array_column($routes, 1))->toBe(['/listings/editor', '/listings/validate']);
    foreach ($routes as $route) {
        expect($route[2]['permission_callback']())->toBe($allowed);
    }
})->with([
    'an editor' => [['edit_posts'], true],
    'a subscriber' => [['read'], false],
    'a visitor' => [[], false],
]);

it('offers the editor the indexed content, with names as text', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post', 'gone'];
    $GLOBALS['wp_options']['meiliscout/indexed_meta_keys'] = ['color', 'price'];
    $GLOBALS['filters']['meiliscout/meta_field_providers'] = [];
    $GLOBALS['filters']['meiliscout/meta_fields'] = [['key' => 'price', 'label' => 'Budget']];
    wpStub('get_post_type_object', fn (string $type) => $type === 'post' ? (object) ['name' => 'post', 'labels' => (object) ['name' => 'Posts &amp; news']] : null);
    wpStub('get_taxonomies', [(object) ['name' => 'category', 'labels' => (object) ['name' => 'Cats &amp; co'], 'hierarchical' => 1, 'object_type' => [3 => 'post']]]);

    $data = BlockListings::editorConfig()->get_data();

    expect($data['unavailable'])->toBeNull()
        ->and($data['postTypes'])->toBe([['name' => 'post', 'label' => 'Posts & news']])
        ->and($data['taxonomies'])->toBe([['name' => 'category', 'label' => 'Cats & co', 'hierarchical' => true, 'postTypes' => ['post']]])
        ->and($data['metaKeys'])->toBe(['color', 'price'])
        ->and($data['metaLabels'])->toBe(['color' => 'color', 'price' => 'Budget'])
        ->and(wpCalls('get_taxonomies'))->toBe([[['public' => true], 'objects']]);
});

it('tells the editor what is wrong with a listing as edited', function () {
    $response = BlockListings::validate(new \WP_REST_Request(['attributes' => ['postTypes' => ['secret']], 'facets' => [['source' => 'meta:nope']]]));

    expect($response->get_data()['errors'])->toBe([
        'The post type "secret" is not indexed (Content › Post types).',
        'The facet "nope" reads the meta key "nope", which is not indexed (Content › Meta keys).',
    ])->and(BlockListings::validate(new \WP_REST_Request(['attributes' => ['postTypes' => ['post']]]))->get_data())->toBe(['errors' => []]);
});

it('accepts a facet in the path where the block has a page, not in a site template', function (string $postType, int $errors) {
    $request = new \WP_REST_Request([
        'attributes' => ['postTypes' => ['post']],
        'facets' => [['source' => 'taxonomy:category', 'path' => 'cat']],
        'postType' => $postType,
    ]);

    expect(BlockListings::validate($request)->get_data()['errors'])->toHaveCount($errors);
})->with([['page', 0], ['post', 0], ['wp_template', 1], ['wp_template_part', 1], ['wp_block', 1], ['', 1]]);

it('keeps the definitions of a post\'s listing blocks, with its page as their route', function (string $type, ?array $route) {
    $post = savedPost([['blockName' => 'core/group', 'attrs' => [], 'innerBlocks' => [block(['perPage' => 3])]], block(['listingId' => ''])], 10, $type);

    BlockListings::save(10, $post);

    $saved = BlockListings::saved();
    expect(array_keys($saved))->toBe(['block-abc'])
        ->and($saved['block-abc']['post'])->toBe(10)
        ->and($saved['block-abc']['args']['per_page'])->toBe(3)
        ->and($saved['block-abc']['args']['route'] ?? null)->toBe($route)
        ->and($saved['block-abc']['posts'])->toBe([])
        ->and(BlockListings::isBlock('block-abc'))->toBeTrue()
        ->and(BlockListings::isBlock('block-other'))->toBeFalse()
        ->and(wpCalls('parse_blocks'))->toBe([['content']]);
})->with([
    ['page', ['page' => 10]],
    ['post', ['post' => 10]],
    ['wp_template', null],
    ['wp_block', null],
]);

it('ignores revisions and autosaves', function (string $kind) {
    $post = savedPost([block()]);
    $kind === 'revision' ? $GLOBALS['revisions'] = [10 => 9] : wpStub('wp_is_post_autosave', 9);

    BlockListings::save(10, $post);

    expect($GLOBALS['wp_options'])->not->toHaveKey(OPTION);
})->with(['revision', 'autosave']);

it('forgets the listings of a trashed post, or of one that lost its block', function (string $status, bool $hasBlock) {
    $GLOBALS['wp_options'][OPTION] = ['block-abc' => ['post' => 10, 'args' => []], 'block-def' => ['post' => 11, 'args' => []]];
    $post = savedPost([block()], 10, 'page', $status);
    wpStub('has_block', $hasBlock);

    BlockListings::save(10, $post);

    expect(array_keys(BlockListings::saved()))->toBe(['block-def']);
})->with(['trashed' => ['trash', true], 'without the block' => ['publish', false]]);

it('shares one listing between a page and its translations, defined by the default language\'s', function () {
    Languages::use(language('en', [10 => 'en', 20 => 'fr'], [10 => ['fr' => 20], 20 => ['en' => 10]]));

    BlockListings::save(10, savedPost([block(['perPage' => 3])], 10));
    BlockListings::save(20, savedPost([block(['perPage' => 9])], 20));

    $entry = BlockListings::saved()['block-abc'];
    expect($entry['post'])->toBe(10)
        ->and($entry['args']['per_page'])->toBe(3)
        ->and($entry['posts'])->toBe(['en' => 10, 'fr' => 20]);

    // The default language's, saved again, redefines it
    BlockListings::save(10, savedPost([block(['perPage' => 5])], 10));

    expect(BlockListings::saved()['block-abc']['args']['per_page'])->toBe(5)
        ->and(BlockListings::saved()['block-abc']['posts'])->toBe(['fr' => 20, 'en' => 10]);

    // Without it, the listing goes on with the translation
    BlockListings::forgetPost(10);

    expect(BlockListings::saved()['block-abc']['post'])->toBe(20)
        ->and(BlockListings::saved()['block-abc']['posts'])->toBe(['fr' => 20]);

    BlockListings::forgetPost(20);

    expect(BlockListings::saved())->toBe([]);
});

it('drops a deleted translation from a listing it does not define', function () {
    $GLOBALS['wp_options'][OPTION] = ['block-abc' => ['post' => 10, 'args' => [], 'posts' => ['en' => 10, 'fr' => 20]]];

    BlockListings::forgetPost(20);

    expect(BlockListings::saved()['block-abc'])->toBe(['post' => 10, 'args' => [], 'posts' => ['en' => 10]]);
});

it('writes nothing when a deleted post held no listing', function () {
    $GLOBALS['wp_options'][OPTION] = 'corrupt';

    BlockListings::forgetPost(10);

    expect($GLOBALS['wp_options'][OPTION])->toBe('corrupt')
        ->and(BlockListings::saved())->toBe([]);
});

it('declares the saved listings, without replacing one already declared', function () {
    $GLOBALS['wp_options'][OPTION] = [
        'block-abc' => ['post' => 10, 'args' => listingArgs(['per_page' => 3])],
        'block-def' => ['post' => 10, 'args' => listingArgs(['per_page' => 4])],
    ];
    DefinitionRegistry::declare('block-def', listingArgs(['per_page' => 8]));

    BlockListings::declareSaved();

    expect(DefinitionRegistry::get('block-abc')->perPage)->toBe(3)
        ->and(DefinitionRegistry::get('block-def')->perPage)->toBe(8);
});

it('declares a listing block as it renders and tells the core pagination its page', function () {
    ranListing(listingResult(definition(id: 'block-abc'), new ListingState(page: 3)));
    $GLOBALS['wp_options'][OPTION] = ['block-abc' => ['post' => 10, 'args' => []]];
    $GLOBALS['posts'] = [10 => new \WP_Post(10, 'page')];
    $block = block(['perPage' => 2]);

    expect(BlockListings::enter($block))->toBe($block)
        ->and(DefinitionRegistry::get('block-abc')->perPage)->toBe(2)
        ->and(DefinitionRegistry::get('block-abc')->route)->toBe(['page' => 10])
        ->and($_GET['query-4-page'])->toBe(3);
});

it('leaves other blocks alone, and listings while the module is off', function (array $block, bool $enabled) {
    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = $enabled;

    expect(BlockListings::enter($block))->toBe($block)
        ->and(DefinitionRegistry::ids())->toBe([])
        // Nothing was entered: the listing block prints nothing
        ->and(BlockListings::renderListing([], 'posts', wpBlock([])))->toBe('');
})->with([
    'another block' => [['blockName' => 'core/group', 'attrs' => ['listingId' => 'abc']], true],
    'a block without id' => [['blockName' => 'meiliscout/listing', 'attrs' => []], true],
    'the module off' => [['blockName' => 'meiliscout/listing', 'attrs' => ['listingId' => 'abc']], false],
]);

it('gives Post Template the listing\'s query, inside its listing only', function () {
    insideListing(2);

    $vars = BlockListings::queryVars(['post_type' => 'page'], wpBlock(['queryId' => 4]));

    expect($vars['post_type'])->toBe(['post'])
        ->and($vars['posts_per_page'])->toBe(6)
        ->and($vars['paged'])->toBe(2)
        ->and(BlockListings::queryVars(['post_type' => 'page'], wpBlock(['queryId' => 5])))->toBe(['post_type' => 'page'])
        ->and(BlockListings::queryVars(['post_type' => 'page'], wpBlock([])))->toBe(['post_type' => 'page']);
});

it('makes Post Template the router region of the results, and says when there is none', function () {
    insideListing();

    $html = BlockListings::postTemplate('<ul>posts</ul>', [], wpBlock(['queryId' => 4]));

    expect($html)->toStartWith('<div id="meiliscout-listing-block-abc-results" class="meiliscout-listing__results"')
        ->toContain('data-wp-router-region="meiliscout-listing-block-abc"')
        ->toContain('data-wp-context="{&quot;listing&quot;:&quot;block-abc&quot;}"')
        ->toContain('role="region" tabindex="-1"')
        ->toEndWith('<ul>posts</ul></div>')
        ->and(BlockListings::postTemplate(" \n", [], wpBlock(['queryId' => 4])))->toContain('<p class="meiliscout-results__empty">No results match these filters.</p>')
        ->and(BlockListings::postTemplate('<ul/>', [], wpBlock(['queryId' => 9])))->toBe('<ul/>');
});

it('leaves Post Template as it is when the listing\'s definition cannot be served', function () {
    BlockListings::enter(block(['postTypes' => ['secret']]));

    expect(BlockListings::postTemplate('<ul/>', [], wpBlock(['queryId' => 4])))->toBe('<ul/>')
        ->and(BlockListings::queryVars(['a' => 1], wpBlock(['queryId' => 4])))->toBe(['a' => 1])
        ->and(BlockListings::pagination('<nav/>', [], wpBlock(['queryId' => 4])))->toBe('<nav/>');
});

it('leaves a pagination outside any listing as it is', function () {
    expect(BlockListings::pagination('<nav/>', [], wpBlock(['queryId' => 4])))->toBe('<nav/>');
});

it('wraps the listing block\'s content, with the form its fields name', function () {
    insideListing();

    $html = BlockListings::renderListing([], '<p>inner</p>', wpBlock([]));

    expect($html)->toStartWith('<div class="wrapper meiliscout-listing" id="meiliscout-listing-block-abc" data-meiliscout="listing"')
        ->toContain('data-wp-context="{&quot;listing&quot;:&quot;block-abc&quot;}"')
        ->toContain('<form id="meiliscout-listing-block-abc-form"')
        ->toEndWith('<p>inner</p></div>')
        // Left: the next listing block starts from nothing
        ->and(BlockListings::renderListing([], '', wpBlock([])))->toBe('');
});

it('shows why a listing block cannot be served to an administrator only, escaped', function (array $capabilities, bool $shown) {
    $GLOBALS['capabilities'] = $capabilities;
    BlockListings::enter(block(['postTypes' => ['<img src=x>']]));

    $html = BlockListings::renderListing([], '<ul>every post</ul>', wpBlock([]));

    expect($html)->not->toContain('<img')->not->toContain('every post');
    $shown
        ? expect($html)->toStartWith('<div class="meiliscout-listing-error" role="alert">')->toContain('&quot;&lt;img src=x&gt;&quot; is not indexed')
        : expect($html)->toBe('');
})->with(['an administrator' => [['manage_options'], true], 'an editor' => [['edit_posts'], false]]);

it('prints a facet or a part of the listing its context names, in the block\'s wrapper', function () {
    insideListing();
    $block = wpBlock(['meiliscout/listing' => 'abc']);

    expect(BlockListings::renderFacet(['source' => 'meta:color'], '', $block))
        ->toStartWith('<div class="wrapper "><form ')
        ->toContain('data-facet="color"')
        ->toEndWith('</div>')
        ->and(BlockListings::renderPart(['part' => 'total'], '', $block))->toContain('data-meiliscout-part="total"');
});

it('prints nothing for a block without a listing, for a part blocks do not offer, or while off', function () {
    insideListing();
    $block = wpBlock(['meiliscout/listing' => 'abc']);

    expect(BlockListings::renderFacet(['source' => 'meta:color'], '', wpBlock([])))->toBe('')
        ->and(BlockListings::renderPart(['part' => 'total'], '', wpBlock([])))->toBe('')
        ->and(BlockListings::renderPart(['part' => 'results'], '', $block))->toBe('')
        ->and(BlockListings::renderPart([], '', $block))->toBe('')
        // An unknown facet says nothing to a visitor, and gets no wrapper
        ->and(BlockListings::renderFacet(['source' => 'meta:nope'], '', $block))->toBe('');

    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = false;

    expect(BlockListings::renderPart(['part' => 'total'], '', $block))->toBe('');
});

it('renders the saved block of the request\'s language again for a fragment', function () {
    Languages::use(language('fr'));
    $GLOBALS['wp_options'][OPTION] = ['block-abc' => ['post' => 10, 'args' => [], 'posts' => ['fr' => 20]]];
    $GLOBALS['posts'] = [20 => new \WP_Post(20, 'page', post_content: 'french')];
    wpStub('parse_blocks', [block(['listingId' => 'other']), block()]);
    wpStub('render_block', fn (array $parsed): string => 'rendered '.$parsed['attrs']['listingId']);

    expect(BlockListings::fragment('block-abc', new ListingState(page: 2), 'https://example.test/fr/'))->toBe('rendered abc')
        ->and(wpCalls('parse_blocks'))->toBe([['french']])
        ->and(\Closure::bind(fn () => self::$requests['block-abc'], null, Listings::class)()[1])->toBe('https://example.test/fr/');
});

it('has no fragment for a listing not saved, a deleted post or a removed block', function () {
    wpStub('parse_blocks', [block(['listingId' => 'other'])]);
    $state = new ListingState;

    expect(BlockListings::fragment('block-abc', $state, ''))->toBeNull();

    $GLOBALS['wp_options'][OPTION] = ['block-abc' => ['post' => 10, 'args' => []]];
    expect(BlockListings::fragment('block-abc', $state, ''))->toBeNull();

    $GLOBALS['posts'] = [10 => new \WP_Post(10, 'page')];
    expect(BlockListings::fragment('block-abc', $state, ''))->toBeNull()
        ->and(wpCalls('render_block'))->toBe([]);
});

it('hooks the editor mode into WordPress', function () {
    $GLOBALS['actions'] = [];

    BlockListings::boot();

    $actions = array_map(fn (array $hooked): array => array_column(array_column($hooked, 'callback'), 1), $GLOBALS['actions']);
    expect($actions)->toBe([
        'init' => ['registerBlocks', 'declareSaved'],
        'save_post' => ['save'],
        'rest_api_init' => ['routes'],
        'delete_post' => ['forgetPost'],
    ])->and(array_map(fn (array $call): array => [$call[0], $call[1][1]], wpCalls('add_filter')))->toBe([
        ['render_block_data', 'enter'],
        ['query_loop_block_query_vars', 'queryVars'],
        ['render_block_core/post-template', 'postTemplate'],
        ['render_block_core/query-pagination', 'pagination'],
        ['block_categories_all', 'category'],
    ]);
});
