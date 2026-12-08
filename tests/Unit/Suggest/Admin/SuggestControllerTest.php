<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Suggest\Admin;

use Pollora\MeiliScout\Suggest\Admin\SuggestController;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;
use Pollora\MeiliScout\Tests\Unit\Admin\FakeMeili;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\keyRoutes;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;

use const Pollora\MeiliScout\Tests\Unit\Admin\NEW_KEY_UID;

use function Pollora\MeiliScout\Tests\Unit\Admin\noMeili;

require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    SuggestRegistry::reset();
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test';
});

afterEach(function () {
    forgetClients();
    leaveSite();
});

it('shows the key without its secret, and where browsers will go', function () {
    $GLOBALS['wp_options']['meiliscout/suggest_key'] = ['uid' => 'u', 'key' => 'secret', 'indexes' => ['posts']];

    expect((new SuggestController)->index()->get_data())->toBe([
        'suggests' => [],
        'key' => ['uid' => 'u', 'indexes' => ['posts']],
        'public_host' => '',
        'effective_host' => 'http://meili.example.test',
    ]);
});

it('shows no key before one is made', function () {
    expect((new SuggestController)->index()->get_data()['key'])->toBeNull();
});

it('replaces the key', function () {
    (new FakeMeili(keyRoutes()))->install();

    expect((new SuggestController)->rotateKey()->get_data()['key'])->toBe(['uid' => NEW_KEY_UID, 'indexes' => ['example_test_posts', 'example_test_taxonomies']]);
});

it('says when the key cannot be made', function () {
    noMeili();
    $GLOBALS['wp_options']['meiliscout/meili_host'] = '';

    $response = (new SuggestController)->rotateKey();

    expect($response->get_error_code())->toBe('meiliscout_suggest_key')
        ->and($response->get_error_data())->toBe(['status' => 503]);
});

it('saves where browsers reach Meilisearch', function () {
    $data = (new SuggestController)->saveHost(new \WP_REST_Request(['public_host' => 'https://search.example.test/']))->get_data();

    expect($data['public_host'])->toBe('https://search.example.test')
        ->and($data['effective_host'])->toBe('https://search.example.test');
});

it('refuses a public host that is not a URL', function () {
    $response = (new SuggestController)->saveHost(new \WP_REST_Request(['public_host' => 'search']));

    expect($response->get_error_code())->toBe('meiliscout_public_host')
        ->and($response->get_error_data())->toBe(['status' => 400])
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/listings_public_host');
});
