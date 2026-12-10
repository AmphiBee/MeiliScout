<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Blocks;

use Pollora\MeiliScout\Suggest\Blocks\BlockSuggests;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;

use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderCleanup;
use function Pollora\MeiliScout\Tests\Unit\Listings\Render\renderWorld;

require_once dirname(__DIR__, 2).'/Listings/Render/support.php';

const OPTION = 'meiliscout/block_suggests';

const ARGS = ['sources' => ['posts' => ['post_types' => ['post']]], 'transport' => 'rest'];

beforeEach(function () {
    renderWorld();
    wpStub('add_query_arg', fn (array $args, string $url): string => $url);
});
afterEach(fn () => renderCleanup());

function suggestBlock(array $attrs): array
{
    return ['blockName' => 'meiliscout/suggest', 'attrs' => $attrs, 'innerBlocks' => []];
}

function savedWith(array $blocks, int $id = 10, string $status = 'publish'): \WP_Post
{
    wpStub('has_block', true);
    wpStub('parse_blocks', $blocks);

    return new \WP_Post($id, 'page', post_status: $status, post_content: 'content');
}

it('makes a field of a block\'s attributes', function () {
    expect(BlockSuggests::args([
        'postTypes' => ['post', 7], 'postsLimit' => '4', 'taxonomies' => [null, 'category'], 'termsLimit' => '2',
        'minChars' => '3', 'recent' => false, 'transport' => 'rest', 'resultsUrl' => 'https://example.test/find/',
    ]))->toBe([
        'sources' => [
            'posts' => ['post_types' => ['post'], 'limit' => 4],
            'terms' => ['type' => 'terms', 'taxonomies' => ['category'], 'limit' => 2],
        ],
        'min_chars' => 3,
        'recent' => false,
        'transport' => 'rest',
        'results_url' => 'https://example.test/find/',
    ])->and(BlockSuggests::args(['resultsUrl' => '']))->toBe(['sources' => [], 'min_chars' => 2, 'recent' => true, 'transport' => 'direct'])
        ->and(BlockSuggests::args(['postTypes' => ['post'], 'taxonomies' => ['category']])['sources'])->toBe([
            'posts' => ['post_types' => ['post'], 'limit' => 5],
            'terms' => ['type' => 'terms', 'taxonomies' => ['category'], 'limit' => 3],
        ]);
});

it('names two blocks alike the same field', function () {
    expect(BlockSuggests::id(['a' => 1]))->toMatch('/^block-[0-9a-f]{12}$/')
        ->toBe(BlockSuggests::id(['a' => 1]))
        ->not->toBe(BlockSuggests::id(['a' => 2]));
});

it('registers the block, rendered by this class', function () {
    BlockSuggests::registerBlock();

    expect(basename(wpCalls('register_block_type')[0][0]))->toBe('suggest')
        ->and(wpCalls('register_block_type')[0][1])->toBe(['render_callback' => [BlockSuggests::class, 'render']]);
});

it('renders its field in the block\'s wrapper, with its label and placeholder', function () {
    $html = BlockSuggests::render(['postTypes' => ['post'], 'transport' => 'rest', 'label' => 'Find "it"', 'placeholder' => '<type>']);

    expect($html)->toStartWith('<div class="wrapper "><div class="meiliscout-suggest"')
        ->toContain('>Find &quot;it&quot;</label>')
        ->toContain('placeholder="&lt;type&gt;"')
        ->and(SuggestRegistry::ids())->toHaveCount(1)
        ->and(wpCalls('wp_enqueue_script_module'))->toBe([['@meiliscout/suggest']]);
});

it('keeps a field already declared under the block\'s id', function () {
    $attributes = ['postTypes' => ['post'], 'transport' => 'rest'];
    SuggestRegistry::declare(BlockSuggests::id(BlockSuggests::args($attributes)), ['sources' => ['posts' => ['post_types' => ['post'], 'label' => 'Declared first']], 'transport' => 'rest']);

    expect(BlockSuggests::render($attributes))->toContain('Declared first');
});

it('shows a visitor nothing for a block that cannot be served', function () {
    expect(BlockSuggests::render([]))->toBe('')
        ->and(wpCalls('get_block_wrapper_attributes'))->toBe([]);
});

it('lets the core Search block, and no other, name a field', function () {
    expect(BlockSuggests::searchAttribute(['title' => 'S'], 'core/search'))->toBe(['title' => 'S', 'attributes' => ['meiliscoutSuggest' => ['type' => 'string', 'default' => '']]])
        ->and(BlockSuggests::searchAttribute(['title' => 'S'], 'core/group'))->toBe(['title' => 'S']);
});

it('turns the Search block into the field it names, keeping its label, placeholder and classes', function () {
    SuggestRegistry::declare('site', ARGS);

    $html = BlockSuggests::searchBlock('<form>core</form>', ['attrs' => ['meiliscoutSuggest' => 'site', 'label' => 'Look', 'placeholder' => 'For', 'className' => 'is-big']]);

    expect($html)->toStartWith('<div class="meiliscout-suggest wp-block-search is-big"')
        ->toContain('>Look</label>')
        ->toContain('placeholder="For"')
        ->not->toContain('core</form>')
        ->and(BlockSuggests::searchBlock('x', ['attrs' => ['meiliscoutSuggest' => 'site']]))->toContain('>Search</label>');
});

it('leaves the Search block as it is without a field it can be', function (array $attrs) {
    SuggestRegistry::declare('broken', ['sources' => []]);

    expect(BlockSuggests::searchBlock('<form>core</form>', ['attrs' => $attrs]))->toBe('<form>core</form>');
})->with([
    'no field named' => [[]],
    'a field not declared' => [['meiliscoutSuggest' => 'nope']],
    'a field that cannot be served' => [['meiliscoutSuggest' => 'broken']],
]);

it('keeps the fields of a post\'s blocks, nested ones too', function () {
    $GLOBALS['wp_options'][OPTION] = ['block-old' => ['post' => 10, 'args' => []], 'block-other' => ['post' => 11, 'args' => []]];
    $post = savedWith([['blockName' => 'core/group', 'attrs' => [], 'innerBlocks' => [suggestBlock(['postTypes' => ['post']])]], 'not a block']);

    BlockSuggests::save(10, $post);

    $args = BlockSuggests::args(['postTypes' => ['post']]);
    expect(BlockSuggests::saved())->toBe(['block-other' => ['post' => 11, 'args' => []], BlockSuggests::id($args) => ['post' => 10, 'args' => $args]]);
});

it('forgets the fields of a trashed post, or of one without the block', function (string $status, bool $hasBlock) {
    $GLOBALS['wp_options'][OPTION] = ['block-old' => ['post' => 10, 'args' => []]];
    $post = savedWith([suggestBlock([])], 10, $status);
    wpStub('has_block', $hasBlock);

    BlockSuggests::save(10, $post);

    expect(BlockSuggests::saved())->toBe([]);
})->with(['trashed' => ['trash', true], 'without the block' => ['publish', false]]);

it('ignores revisions and autosaves', function (string $kind) {
    $post = savedWith([suggestBlock([])]);
    $kind === 'revision' ? $GLOBALS['revisions'] = [10 => 9] : wpStub('wp_is_post_autosave', 9);

    BlockSuggests::save(10, $post);

    expect($GLOBALS['wp_options'])->not->toHaveKey(OPTION);
})->with(['revision', 'autosave']);

it('drops a deleted post\'s fields, writing only when it had some', function () {
    $GLOBALS['wp_options'][OPTION] = ['block-a' => ['post' => 10, 'args' => []], 'block-b' => ['post' => 11, 'args' => []]];

    BlockSuggests::forgetPost(10);
    expect(array_keys(BlockSuggests::saved()))->toBe(['block-b']);

    $GLOBALS['wp_options'][OPTION] = 'corrupt';
    BlockSuggests::forgetPost(10);
    expect($GLOBALS['wp_options'][OPTION])->toBe('corrupt')
        ->and(BlockSuggests::saved())->toBe([]);
});

it('declares the saved fields, without replacing one already declared', function () {
    $GLOBALS['wp_options'][OPTION] = ['block-a' => ['post' => 10, 'args' => ARGS], 'block-b' => ['post' => 10, 'args' => ARGS]];
    SuggestRegistry::declare('block-b', ARGS + ['min_chars' => 4]);

    BlockSuggests::declareSaved();

    expect(SuggestRegistry::get('block-a')->minChars)->toBe(2)
        ->and(SuggestRegistry::get('block-b')->minChars)->toBe(4);
});

it('opens the editor\'s endpoint to those who edit posts only', function (array $capabilities, bool $allowed) {
    $GLOBALS['capabilities'] = $capabilities;

    BlockSuggests::routes();

    $route = wpCalls('register_rest_route')[0];
    expect($route[1])->toBe('/suggest/editor')
        ->and($route[2]['permission_callback']())->toBe($allowed);
})->with(['an editor' => [['edit_posts'], true], 'a subscriber' => [['read'], false]]);

it('offers the editor the indexed content and the fields declared in code that work', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post', 'gone'];
    $GLOBALS['wp_options']['meiliscout/indexed_taxonomies'] = ['category', 'nope'];
    wpStub('get_post_type_object', function (string $type): ?\WP_Post_Type {
        if ($type !== 'post') {
            return null;
        }
        $object = new \WP_Post_Type;
        $object->name = 'post';
        $object->labels = (object) ['name' => 'Posts &amp; news'];

        return $object;
    });
    wpStub('get_taxonomy', function (string $name): \WP_Taxonomy|false {
        if ($name !== 'category') {
            return false;
        }
        $object = new \WP_Taxonomy;
        $object->name = 'category';
        $object->labels = (object) ['name' => 'Cats &amp; co'];

        return $object;
    });
    SuggestRegistry::declare('site', ARGS);
    SuggestRegistry::declare('block-abc', ARGS);
    SuggestRegistry::declare('broken', ['sources' => []]);

    $data = BlockSuggests::editorConfig()->get_data();

    expect($data['postTypes'])->toBe([['name' => 'post', 'label' => 'Posts & news']])
        ->and($data['taxonomies'])->toBe([['name' => 'category', 'label' => 'Cats & co']])
        ->and($data['suggests'])->toBe(['site']);
});

it('hooks the blocks into WordPress', function () {
    $GLOBALS['actions'] = [];

    BlockSuggests::boot();

    $actions = array_map(fn (array $hooked): array => array_column(array_column($hooked, 'callback'), 1), $GLOBALS['actions']);
    expect($actions)->toBe([
        'init' => ['registerBlock', 'declareSaved'],
        'save_post' => ['save'],
        'delete_post' => ['forgetPost'],
        'rest_api_init' => ['routes'],
    ])->and(array_map(fn (array $call): array => [$call[0], $call[1][1]], wpCalls('add_filter')))->toBe([
        ['register_block_type_args', 'searchAttribute'],
        ['render_block_core/search', 'searchBlock'],
    ]);
});
