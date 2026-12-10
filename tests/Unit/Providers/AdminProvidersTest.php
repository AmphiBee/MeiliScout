<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Providers;

use Meilisearch\Client;
use Pollora\MeiliScout\Providers\Admin\AdminServiceProvider;
use Pollora\MeiliScout\Providers\Admin\IndexationServiceProvider;
use Pollora\MeiliScout\Providers\Admin\MigrationServiceProvider;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\IndexingLogger;
use Pollora\MeiliScout\Services\IndexNames;

use function Pollora\MeiliScout\Tests\Unit\Services\callsOf;
use function Pollora\MeiliScout\Tests\Unit\Services\fakeEngine;
use function Pollora\MeiliScout\Tests\Unit\Services\freshIndexingState;

use Pollora\MeiliScout\Tests\Unit\Services\PlainPosts;

use function Pollora\MeiliScout\Tests\Unit\Services\restoreIndexingState;

require_once dirname(__DIR__).'/Services/indexingDoubles.php';

function configureMeilisearch(): void
{
    update_option('meiliscout/meili_host', 'https://meili.example.test');
    update_option('meiliscout/meili_key', 'admin-key');
}

/** The client every service gets from the factory. */
function connectedTo(Client $client): void
{
    (new \ReflectionProperty(ClientFactory::class, 'instance'))->setValue(null, $client);
}

function output(\Closure $render): string
{
    ob_start();
    $render();

    return (string) ob_get_clean();
}

beforeEach(function () {
    freshIndexingState();
    $this->capabilities = $GLOBALS['capabilities'] ?? null;
    $GLOBALS['capabilities'] = ['manage_options'];
    $this->request = [$_GET, $_POST];
    $_GET = $_POST = [];
    wpStub('admin_url', fn (string $path = '') => "https://example.test/wp-admin/{$path}");
    // Both end the request in WordPress
    wpStub('wp_die', fn (string $message) => throw new \DomainException($message));
    wpStub('wp_safe_redirect', fn (string $url) => throw new \OverflowException($url));
});

afterEach(function () {
    [$_GET, $_POST] = $this->request;
    $GLOBALS['capabilities'] = $this->capabilities;
    restoreIndexingState();
});

it('runs the indexation hooks only once Meilisearch is configured', function (string $provider, array $hooks) {
    (new $provider)->register();
    expect($GLOBALS['actions'])->toBe([]);

    configureMeilisearch();
    (new $provider)->register();

    expect(array_keys($GLOBALS['actions']))->toBe($hooks);
})->with([
    'indexation' => [IndexationServiceProvider::class, ['meiliscout_process_indexation', 'meiliscout/schedule_indexation']],
    'migration' => [MigrationServiceProvider::class, ['admin_notices', 'admin_post_meiliscout_delete_legacy_indexes']],
]);

it('runs the indexation WP-Cron asks for, emptying the indexes or not', function (bool $clear, int $swaps) {
    connectedTo(fakeEngine($this, $calls));
    (new \ReflectionProperty(IndexingLogger::class, 'instance'))->setValue(null, $this->createMock(IndexingLogger::class));
    $GLOBALS['filters']['meiliscout/indexables'] = [new PlainPosts];

    (new IndexationServiceProvider)->processIndexation(['clear_indices' => $clear]);

    expect(callsOf($calls, 'swap'))->toHaveCount($swaps)
        ->and(callsOf($calls, 'create'))->not->toBe([]);
})->with([
    'in place' => [false, 0],
    'rebuilt' => [true, 1],
]);

it('adds the admin page for administrators', function () {
    wpStub('add_menu_page', 'toplevel_page_meiliscout');
    $provider = new AdminServiceProvider;

    $provider->register();
    $provider->addMenu();

    expect(array_keys($GLOBALS['actions']))->toBe(['init', 'admin_menu', 'admin_enqueue_scripts', 'rest_api_init'])
        ->and(array_slice(wpCalls('add_menu_page')[0], 0, 4))->toBe(['MeiliScout', 'MeiliScout', 'manage_options', 'meiliscout'])
        ->and(wpCalls('add_menu_page')[0][4])->toBe([$provider, 'render']);
});

it('prints the element the app mounts on', function () {
    expect(output(fn () => (new AdminServiceProvider)->render()))->toContain('id="meiliscout-admin"')->toContain('Loading');
});

it('loads no asset on another admin page', function () {
    wpStub('add_menu_page', 'toplevel_page_meiliscout');
    $provider = new AdminServiceProvider;
    $provider->addMenu();

    $provider->enqueueAssets('edit.php');

    expect(wpCalls('wp_enqueue_script'))->toBe([])
        ->and(wpCalls('wp_enqueue_style'))->toBe([]);
});

it('registers every REST route for administrators only', function () {
    (new AdminServiceProvider)->registerRoutes();

    $routes = wpCalls('register_rest_route');
    $permissions = [];
    foreach ($routes as [$namespace, $path, $args]) {
        foreach (isset($args['callback']) ? [$args] : array_filter($args, 'is_array') as $endpoint) {
            $permissions[] = $endpoint['permission_callback'];
        }
    }
    $GLOBALS['capabilities'] = ['edit_posts'];

    expect(count($routes))->toBeGreaterThan(10)
        ->and(array_unique(array_column($routes, 0)))->toBe(['meiliscout/v1'])
        ->and(count($permissions))->toBeGreaterThanOrEqual(count($routes))
        ->and(array_filter($permissions, static fn (callable $permission): bool => $permission() !== false))->toBe([]);
});

it('shows no notice to other users, nor on the plugin\'s own page', function (array $capabilities, array $get) {
    $GLOBALS['capabilities'] = $capabilities;
    $_GET = $get;
    update_option('meiliscout/last_indexing_structure', []);

    expect(output(fn () => (new MigrationServiceProvider)->renderNotices()))->toBe('');
})->with([
    'not an administrator' => [['edit_posts'], []],
    'the MeiliScout page' => [['manage_options'], ['page' => 'meiliscout']],
]);

it('asks for a full indexation while searches read the previous indexes', function () {
    update_option('meiliscout/last_indexing_structure', []);
    update_option('meiliscout/legacy_indexes', ['older']);

    $html = output(fn () => (new MigrationServiceProvider)->renderNotices());

    expect($html)->toContain('notice-warning')
        ->toContain('<code>posts, taxonomies</code>')
        ->toContain('<code>example_test_posts, example_test_taxonomies</code>')
        ->toContain('href="https://example.test/wp-admin/admin.php?page=meiliscout#/indexation"')
        ->not->toContain('<form');
});

it('offers to delete the indexes searches left, with a nonce', function () {
    update_option('meiliscout/legacy_indexes', ['posts', '<old>']);
    wpStub('wp_nonce_field', function (string $action) {
        echo "<input name=\"_wpnonce\" value=\"nonce-of-{$action}\">";
    });

    $html = output(fn () => (new MigrationServiceProvider)->renderNotices());

    expect($html)->toContain('notice-info')
        ->toContain('<code>posts, &lt;old&gt;</code>')
        ->toContain('action="https://example.test/wp-admin/admin-post.php"')
        ->toContain('value="meiliscout_delete_legacy_indexes"')
        ->toContain('nonce-of-meiliscout_delete_legacy_indexes')
        ->not->toContain('notice-warning');
});

it('says nothing when there is nothing to migrate or delete', function () {
    expect(output(fn () => (new MigrationServiceProvider)->renderNotices()))->toBe('');
});

it('confirms the deletion after the redirect', function () {
    $_GET = ['meiliscout_legacy_deleted' => '1'];

    expect(output(fn () => (new MigrationServiceProvider)->renderNotices()))->toContain('notice-success')->toContain('deleted');
});

it('refuses to delete indexes without the capability and a valid nonce', function (array $capabilities, array $post, bool $nonceValid) {
    connectedTo(fakeEngine($this, $calls));
    update_option('meiliscout/legacy_indexes', ['posts']);
    $GLOBALS['capabilities'] = $capabilities;
    $_POST = $post;
    wpStub('wp_verify_nonce', $nonceValid);

    expect(fn () => (new MigrationServiceProvider)->deleteLegacyIndexes())->toThrow(\DomainException::class, 'not allowed');

    expect($calls)->toBe([])
        ->and(wpCalls('wp_die')[0][1])->toBe(403);
})->with([
    'not an administrator' => [['edit_posts'], ['_wpnonce' => 'n'], true],
    'no nonce' => [['manage_options'], [], true],
    'a wrong nonce' => [['manage_options'], ['_wpnonce' => 'n'], false],
]);

it('deletes the previous indexes, then goes back with a confirmation', function () {
    connectedTo(fakeEngine($this, $calls));
    update_option('meiliscout/legacy_indexes', ['posts']);
    $_POST = ['_wpnonce' => 'n'];
    wpStub('wp_verify_nonce', true);
    wpStub('wp_get_referer', 'https://example.test/wp-admin/plugins.php');
    wpStub('add_query_arg', fn (string $key, string $value, string $url) => "{$url}?{$key}={$value}");

    expect(fn () => (new MigrationServiceProvider)->deleteLegacyIndexes())
        ->toThrow(\OverflowException::class, 'https://example.test/wp-admin/plugins.php?meiliscout_legacy_deleted=1');

    expect($calls)->toBe([['drop', 'posts']])
        ->and(wpCalls('wp_verify_nonce'))->toBe([['n', 'meiliscout_delete_legacy_indexes']])
        ->and(IndexNames::legacyIndexes())->toBe([]);
});

it('goes back without a confirmation when the deletion fails', function () {
    update_option('meiliscout/legacy_indexes', ['posts']);
    $_POST = ['_wpnonce' => 'n'];
    wpStub('wp_verify_nonce', true);
    wpStub('wp_get_referer', false);

    expect(fn () => (new MigrationServiceProvider)->deleteLegacyIndexes())
        ->toThrow(\OverflowException::class, 'https://example.test/wp-admin/');

    expect(wpCalls('add_query_arg'))->toBe([])
        ->and(IndexNames::legacyIndexes())->toBe(['posts']);
});
