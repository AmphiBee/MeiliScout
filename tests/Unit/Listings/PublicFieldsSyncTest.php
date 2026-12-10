<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings;

use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Pollora\MeiliScout\Indexables\PostIndexable;
use Pollora\MeiliScout\Indexables\TaxonomyIndexable;
use Pollora\MeiliScout\Listings\PublicFields;
use Pollora\MeiliScout\Services\IndexNames;
use Pollora\MeiliScout\Suggest\Definition\SuggestRegistry;

require_once __DIR__.'/standIns.php';

beforeEach(fn () => freshSite());
afterEach(function () {
    // The module's flag is static
    PublicFields::boot(false);
    forgetSite();
});

/** The filter a boot added to a hook. */
function filterOf(string $hook): \Closure
{
    foreach (wpCalls('add_filter') as [$name, $callback]) {
        if ($name === $hook) {
            return $callback;
        }
    }

    throw new \LogicException("No filter on {$hook}");
}

test('with the module on, the indexes return the public fields and count enough values', function () {
    PublicFields::boot(true);

    expect(PublicFields::active())->toBeTrue()
        ->and(filterOf('meiliscout/post/displayed_attributes')(['*']))->toBe(PublicFields::FIELDS)
        ->and(filterOf('meiliscout/term/displayed_attributes')(['*']))->toBe(PublicFields::TERM_FIELDS)
        ->and(filterOf('meiliscout/term/displayed_attributes')(['name']))->toBe(['name'])
        ->and(filterOf('meiliscout/post/max_values_per_facet')(100))->toBe(1000)
        ->and(filterOf('meiliscout/post/max_values_per_facet')(5000))->toBe(5000)
        ->and($GLOBALS['actions'][PublicFields::SYNC_HOOK][0]['callback'])->toBe([PublicFields::class, 'sync']);
});

test('with the module off and no suggest field, the indexes return every field', function () {
    PublicFields::boot(false);

    expect(PublicFields::active())->toBeFalse()
        ->and(filterOf('meiliscout/post/displayed_attributes')(['*']))->toBe(['*'])
        ->and(filterOf('meiliscout/term/displayed_attributes')(['*']))->toBe(['*'])
        ->and(array_column(wpCalls('add_filter'), 0))->not->toContain('meiliscout/post/max_values_per_facet');
});

test('a declared suggest field is enough to restrict them, and its metas are public', function () {
    PublicFields::boot(false);
    SuggestRegistry::declare('site', ['sources' => ['p' => ['post_types' => ['post']]], 'public_metas' => ['color']]);
    SuggestRegistry::declare('broken', ['public_metas' => ['price']]);

    expect(filterOf('meiliscout/post/displayed_attributes')(['*']))->toBe([...PublicFields::FIELDS, 'metas.color'])
        ->and(filterOf('meiliscout/term/displayed_attributes')(['*']))->toBe(PublicFields::TERM_FIELDS);
});

test('a site that never ran the module has nothing to push', function () {
    PublicFields::boot(false);
    $GLOBALS['cron'] = [];
    $GLOBALS['actions']['wp_loaded'][0]['callback']();

    expect(wpCalls('wp_schedule_single_event'))->toBe([]);
});

test('a changed list is pushed in the background, once', function () {
    $GLOBALS['cron'] = [];
    PublicFields::boot(true);

    PublicFields::watch();
    PublicFields::watch();

    expect(wpCalls('wp_schedule_single_event'))->toHaveCount(1)
        ->and(wpCalls('wp_schedule_single_event')[0][1])->toBe(PublicFields::SYNC_HOOK);

    // A listing makes one more field public: the push pending covers it
    declareListing(['public_metas' => ['price']]);
    PublicFields::watch();

    expect(wpCalls('wp_schedule_single_event'))->toHaveCount(1);

    // Once it ran, the next change is scheduled again
    $GLOBALS['cron'] = [];
    declareListing(['public_metas' => ['color']], 'other');
    PublicFields::watch();

    expect(wpCalls('wp_schedule_single_event'))->toHaveCount(2);
    unset($GLOBALS['cron']);
});

/**
 * A Meilisearch whose indexes record the settings they are sent.
 *
 * @param  list<string>  $missing  Indexes that do not exist
 */
function settingsClient($test, \ArrayObject $sent, array $missing = []): void
{
    $client = (fn () => $this->createStub(Client::class))->call($test);
    $client->method('getIndex')->willReturnCallback(function (string $name) use ($test, $missing) {
        if (in_array($name, $missing, true)) {
            throw new \RuntimeException('index_not_found');
        }

        return (fn () => $this->createStub(Indexes::class))->call($test);
    });
    $client->method('index')->willReturnCallback(function (string $name) use ($test, $sent) {
        $index = (fn () => $this->createStub(Indexes::class))->call($test);
        $index->method('updateSettings')->willReturnCallback(function (array $settings) use ($name, $sent): array {
            $sent[$name] = $settings;

            return [];
        });

        return $index;
    });
    useClient($client);
}

test('the posts and taxonomies indexes get their settings, only when they changed', function () {
    PublicFields::boot(true);
    $GLOBALS['filters']['meiliscout/post/displayed_attributes'] = PublicFields::FIELDS;
    $GLOBALS['filters']['meiliscout/indexables'] = [new PostIndexable, new TaxonomyIndexable, new \stdClass];
    $sent = new \ArrayObject;
    settingsClient($this, $sent);

    PublicFields::sync();

    expect(array_keys($sent->getArrayCopy()))->toBe([IndexNames::active('posts'), IndexNames::active('taxonomies')])
        ->and($sent[IndexNames::active('posts')]['displayedAttributes'])->toBe(PublicFields::FIELDS);

    $sent->exchangeArray([]);
    PublicFields::sync();

    expect($sent->count())->toBe(0);
});

test('an index that does not exist is logged and not created', function () {
    $sent = new \ArrayObject;
    settingsClient($this, $sent, [IndexNames::active('posts')]);
    $log = (string) tempnam(sys_get_temp_dir(), 'ms');
    $previous = ini_set('error_log', $log);

    PublicFields::sync();

    ini_set('error_log', (string) $previous);
    $logged = (string) file_get_contents($log);
    unlink($log);

    expect(array_keys($sent->getArrayCopy()))->toBe([IndexNames::active('taxonomies')])
        ->and($logged)->toContain('could not update the fields the index '.IndexNames::active('posts').' returns: index_not_found');
});

test('without a client nothing is attempted', function () {
    $log = (string) tempnam(sys_get_temp_dir(), 'ms');
    $previous = ini_set('error_log', $log);

    PublicFields::sync();

    ini_set('error_log', (string) $previous);
    $logged = (string) file_get_contents($log);
    unlink($log);

    expect($logged)->toBe('');
});
