<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest;

use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Suggest\Suggest;
use Pollora\MeiliScout\Suggest\SuggestServiceProvider;
use Pollora\MeiliScout\Suggest\Transport\RestController;

use function Pollora\MeiliScout\Tests\Unit\Listings\forgetSite;
use function Pollora\MeiliScout\Tests\Unit\Listings\freshSite;

require_once dirname(__DIR__).'/Listings/standIns.php';

beforeEach(function () {
    $GLOBALS['listings_wordpress'] = true;
    freshSite();
    wpStub('wp_interactivity_process_directives', fn (string $html) => $html);
    wpStub('rest_url', fn (string $path) => 'https://example.test/wp-json/'.$path);
    wpStub('add_query_arg', fn (array $args, string $url) => $url);
    wpStub('get_search_query', '');
    // No search key can be made: the field stays a plain search
    wpStub('get_transient', fn (string $key) => $key === 'meiliscout_suggest_key_failed');
    wpStub('wp_interactivity_data_wp_context', function (array $context) {
        $GLOBALS['suggest_context'] = $context;

        return 'data-wp-context="{}"';
    });
});
afterEach(function () {
    forgetSite();
    unset($GLOBALS['suggest_context']);
    $GLOBALS['listings_wordpress'] = false;
});

function field(array $args = []): void
{
    SuggestRegistry::declare('site', $args + ['sources' => ['posts' => ['post_types' => ['post']]]]);
}

test('the client and its look are registered under their handles', function () {
    wpStub('plugins_url', fn (string $path) => 'https://example.test/plugin/'.$path);
    Suggest::boot();

    expect($GLOBALS['actions']['init'][0]['callback'])->toBe([Suggest::class, 'register']);

    Suggest::register();

    expect(wpCalls('wp_register_style')[0][0])->toBe(Suggest::STYLE)
        ->and(wpCalls('wp_register_style')[0][1])->toBe('https://example.test/plugin/build/suggest/style.css')
        ->and(wpCalls('wp_add_inline_style')[0][0])->toBe(Suggest::STYLE)
        ->and(wpCalls('wp_register_script_module')[0][0])->toBe(Suggest::MODULE)
        ->and(wpCalls('wp_register_script_module')[0][1])->toBe('https://example.test/plugin/build/suggest/view.js');
});

test('a printed field loads its script, look and texts', function () {
    field(['transport' => 'rest']);

    $html = Suggest::render('site', ['label' => 'Find']);

    expect($html)->toContain('meiliscout-suggest')->toContain('Find')
        ->and(wpCalls('wp_enqueue_script_module'))->toBe([[Suggest::MODULE]])
        ->and(wpCalls('wp_enqueue_style'))->toBe([[Suggest::STYLE]])
        ->and(wpCalls('wp_interactivity_state'))->toBe([[Suggest::NAMESPACE, ['i18n' => Suggest::i18n()]]]);
});

test('the look can be left out', function () {
    field(['transport' => 'rest']);
    $GLOBALS['filters']['meiliscout/suggest/load_styles'] = false;

    Suggest::render('site');

    expect(wpCalls('wp_enqueue_style'))->toBe([]);
});

test('through WordPress no token is made, directly one is asked for', function (string $transport, bool $ready, int $asked) {
    field(['transport' => $transport]);

    Suggest::render('site');

    expect($GLOBALS['suggest_context']['ready'])->toBe($ready)
        ->and($GLOBALS['suggest_context']['token'])->toBeNull()
        ->and(wpCalls('get_transient'))->toHaveCount($asked);
})->with([
    'rest' => ['rest', true, 0],
    'direct' => ['direct', false, 1],
]);

test('only an administrator is told why a field does not show', function (string $id, string $message) {
    SuggestRegistry::declare('broken', []);

    expect(Suggest::render($id))->toBe('')
        ->and(wpCalls('wp_enqueue_script_module'))->toBe([]);

    wpStub('current_user_can', fn (string $capability) => $capability === 'manage_options');

    expect(Suggest::render($id))->toStartWith('<p class="meiliscout-suggest__error">')->toContain($message);
})->with([
    'an unknown one' => ['unknown', 'no suggest &quot;unknown&quot; is declared'],
    'an invalid one' => ['broken', 'sources is required'],
]);

test('the client\'s texts carry the plural forms', function () {
    expect(Suggest::i18n())->toBe([
        'results' => ['zero' => '%d results', 'one' => '%d result', 'many' => '%d results'],
        'empty' => 'No suggestion for “%s”.',
        'error' => 'Suggestions are not available right now. Press Enter to search.',
    ]);
});

test('the theme functions declare and print a field', function () {
    require_once dirname(__DIR__, 3).'/src/Suggest/functions.php';
    meiliscout_register_suggest('site', ['transport' => 'rest', 'sources' => ['posts' => ['post_types' => ['post']]]]);

    ob_start();
    meiliscout_suggest('site', ['label' => 'Find me']);

    expect(ob_get_clean())->toContain('Find me')
        ->and(meiliscout_get_suggest('site', ['label' => 'Returned']))->toContain('Returned')
        ->and(meiliscout_get_suggest('nothing'))->toBe('');
});

test('the provider makes the functions available and hooks the endpoint and the client', function () {
    (new \ReflectionClass(SuggestServiceProvider::class))->newInstanceWithoutConstructor()->register();

    expect(function_exists('meiliscout_register_suggest'))->toBeTrue()
        ->and($GLOBALS['actions']['rest_api_init'][0]['callback'])->toBe([RestController::class, 'routes'])
        ->and(array_column($GLOBALS['actions']['init'], 'callback'))->toContain([Suggest::class, 'register']);
});
