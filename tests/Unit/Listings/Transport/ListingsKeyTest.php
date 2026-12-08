<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Transport;

use Pollora\MeiliScout\Listings\Transport\ListingsKey;
use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\keyRoutes;
use function Pollora\MeiliScout\Tests\Unit\Admin\logged;
use function Pollora\MeiliScout\Tests\Unit\Admin\noMeili;

use const Pollora\MeiliScout\Tests\Unit\Admin\NEW_KEY_UID;

require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

beforeEach(fn () => freshSite());
afterEach(fn () => forgetClients());

function savedListingsKey(array $saved = []): void
{
    $GLOBALS['wp_options']['meiliscout/listings_key'] = $saved + ['uid' => 'old-uid', 'key' => 'old-key', 'index' => 'example_test_posts'];
}

it('makes a key that can only search the posts index, and keeps it', function () {
    $meili = (new FakeMeili(keyRoutes()))->install();

    $key = ListingsKey::get();

    expect($key)->toBe(['uid' => NEW_KEY_UID, 'key' => str_repeat('k', 64)])
        ->and($meili->sent('POST', '/keys')[0]['body'])->toMatchArray([
            'uid' => NEW_KEY_UID,
            'actions' => ['search'],
            'indexes' => ['example_test_posts'],
            'expiresAt' => null,
        ])
        ->and($meili->sent('POST', '/keys')[0]['key'])->toBe('admin-key')
        ->and($GLOBALS['wp_options']['meiliscout/listings_key'])->toBe(['uid' => NEW_KEY_UID, 'key' => str_repeat('k', 64), 'index' => 'example_test_posts']);
});

it('uses the saved key without asking Meilisearch', function () {
    savedListingsKey();
    $meili = (new FakeMeili)->install();

    expect(ListingsKey::get())->toBe(['uid' => 'old-uid', 'key' => 'old-key'])
        ->and($meili->requests)->toBe([]);
});

it('replaces a key made for an index searches no longer read, and deletes it', function () {
    savedListingsKey(['index' => 'posts']);
    $meili = (new FakeMeili(keyRoutes() + ['DELETE /keys/old-uid' => [204, null]]))->install();

    expect(ListingsKey::get()['uid'])->toBe(NEW_KEY_UID)
        ->and($meili->sent('DELETE', '/keys/old-uid'))->toHaveCount(1);
});

it('replaces the key when asked, even a current one', function () {
    savedListingsKey();
    $meili = (new FakeMeili(keyRoutes() + ['DELETE /keys/old-uid' => [204, null]]))->install();

    expect(ListingsKey::rotate()['uid'])->toBe(NEW_KEY_UID)
        ->and(wpCalls('delete_transient'))->toBe([['meiliscout_listings_key_failed']])
        ->and($meili->sent('DELETE', '/keys/old-uid'))->toHaveCount(1);
});

it('keeps the new key when the previous one is already gone', function () {
    savedListingsKey();
    (new FakeMeili(keyRoutes()))->install();

    expect(ListingsKey::rotate()['uid'])->toBe(NEW_KEY_UID)
        ->and($GLOBALS['wp_options']['meiliscout/listings_key']['uid'])->toBe(NEW_KEY_UID);
});

it('keeps what it has and waits five minutes after a refusal', function () {
    savedListingsKey(['index' => 'posts']);
    $meili = (new FakeMeili(['POST /keys' => [403, ['message' => 'Not allowed.', 'code' => 'invalid_api_key', 'type' => 'auth', 'link' => '']]]))->install();

    $first = 'unset';
    $log = logged(function () use (&$first) {
        $first = ListingsKey::get();
    });

    expect($first)->toBeNull()
        ->and($log)->toContain('could not create the listings key: Not allowed.')
        ->and(wpCalls('set_transient'))->toBe([['meiliscout_listings_key_failed', 1, 300]])
        ->and(ListingsKey::get())->toBeNull()
        ->and($meili->sent('POST', '/keys'))->toHaveCount(1)
        ->and($meili->requests)->toHaveCount(1)
        ->and($GLOBALS['wp_options']['meiliscout/listings_key']['uid'])->toBe('old-uid');
});

it('makes no key without a Meilisearch to ask', function () {
    noMeili();

    expect(ListingsKey::get())->toBeNull()
        ->and(wpCalls('set_transient'))->toBe([]);
});

it('tells which key is saved without its secret, or nothing', function (mixed $saved, ?array $expected) {
    $GLOBALS['wp_options']['meiliscout/listings_key'] = $saved;

    expect(ListingsKey::saved())->toBe($expected);
})->with([
    'a key' => [['uid' => 'u', 'key' => 'secret', 'index' => 'posts'], ['uid' => 'u', 'index' => 'posts']],
    'no index' => [['uid' => 'u', 'key' => 'secret'], null],
    'no uid' => [['index' => 'posts'], null],
    'nothing' => [null, null],
]);
