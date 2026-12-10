<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Render;

use Pollora\MeiliScout\Listings\Render\UiKit;

require_once __DIR__.'/support.php';

beforeEach(fn () => renderWorld());
afterEach(fn () => renderCleanup());

it('answers on template_redirect', function () {
    UiKit::boot();

    expect(end($GLOBALS['actions']['template_redirect']))->toBe(['callback' => [UiKit::class, 'maybeRender'], 'priority' => 1]);
});

it('stays closed without WP_DEBUG, even to an administrator, unless a filter opens it', function () {
    $GLOBALS['capabilities'] = ['manage_options'];
    expect(UiKit::enabled())->toBe(defined('WP_DEBUG') && WP_DEBUG);

    $GLOBALS['filters']['meiliscout/listings/ui_kit'] = true;
    expect(UiKit::enabled())->toBeTrue();
});

it('sends nothing without its query var, or to who may not see it', function (array $get, bool $allowed) {
    $_GET = $get;
    $GLOBALS['filters']['meiliscout/listings/ui_kit'] = $allowed;

    UiKit::maybeRender();

    expect(wpCalls('status_header'))->toBe([]);
})->with([
    'no query var' => [[], true],
    'not allowed' => [[UiKit::QUERY_VAR => ''], false],
]);
