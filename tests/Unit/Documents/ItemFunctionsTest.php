<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Documents;

use Meilisearch\Exceptions\ApiException;
use Pollora\MeiliScout\Config\RealtimeIndexing;
use Pollora\MeiliScout\Documents\DocumentsServiceProvider;
use Pollora\MeiliScout\Documents\DocumentWriter;
use Pollora\MeiliScout\Services\ClientFactory;
use Pollora\MeiliScout\Services\MeilisearchUnavailableException;

use function Pollora\MeiliScout\Tests\Unit\Services\callsOf;
use function Pollora\MeiliScout\Tests\Unit\Services\fakeEngine;
use function Pollora\MeiliScout\Tests\Unit\Services\freshIndexingState;
use function Pollora\MeiliScout\Tests\Unit\Services\meiliError;

use Pollora\MeiliScout\Tests\Unit\Services\PlainPosts;

use function Pollora\MeiliScout\Tests\Unit\Services\restoreIndexingState;

require_once dirname(__DIR__).'/Services/indexingDoubles.php';

beforeEach(function () {
    freshIndexingState();
    (new DocumentsServiceProvider)->register();
});

afterEach(fn () => restoreIndexingState());

it('offers plugins a function writing their items at once', function () {
    (new \ReflectionProperty(ClientFactory::class, 'instance'))->setValue(null, fakeEngine($this, $calls));

    $sent = meiliscout_sync_items(new PlainPosts, [new \WP_Post(1, 'post', 'One')]);
    meiliscout_delete_items(new PlainPosts, 'ID = 1');

    expect($sent)->toBe(1)
        ->and(callsOf($calls, 'add'))->toBe([['example_test_posts', [['ID' => 1, 'post_title' => 'One']]]])
        ->and(callsOf($calls, 'deleteMany'))->toBe([['example_test_posts', ['filter' => 'ID = 1']]]);
});

it('queues them instead when the site indexes asynchronously', function () {
    RealtimeIndexing::save(RealtimeIndexing::ASYNC);
    $GLOBALS['filters']['meiliscout/indexables'] = [new PlainPosts];

    meiliscout_sync_items(new PlainPosts, [new \WP_Post(1)]);

    expect(get_option('meiliscout/async_queue'))->toHaveCount(1);
});

it('says Meilisearch is not configured instead of losing a write', function () {
    expect(fn () => meiliscout_delete_items(new PlainPosts, 'ID = 1'))->toThrow(MeilisearchUnavailableException::class);
});

it('does not take a refusal to look the index up for its absence', function () {
    $writer = new DocumentWriter(fakeEngine($this, $calls, failures: ['getIndex' => meiliError(403)]));

    expect(fn () => $writer->delete(new PlainPosts, 'ID = 1'))->toThrow(ApiException::class);
    expect($calls)->toBe([]);
});
