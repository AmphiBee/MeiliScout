<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Admin;

use Pollora\MeiliScout\Admin\Rest\OverviewController;
use Pollora\MeiliScout\Embedders\Embedders;
use Pollora\MeiliScout\Services\IndexNames;

require_once __DIR__.'/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    $this->logs = freshLogs();
    wpStub('_get_cron_array', []);
});

afterEach(function () {
    forgetLogger($this->logs);
    leaveSite();
});

function indexRoutes(string $name, array $stats): array
{
    return [
        "GET /indexes/{$name}" => ['uid' => $name, 'primaryKey' => 'ID', 'createdAt' => '2026-01-01T00:00:00Z', 'updatedAt' => '2026-03-04T05:06:07Z'],
        "GET /indexes/{$name}/stats" => $stats,
    ];
}

function overview(FakeMeili $meili): array
{
    $GLOBALS['wp_options']['meiliscout/meili_host'] = MEILI;
    $GLOBALS['wp_options']['meiliscout/meili_key'] = 'saved-admin';
    $meili->install();

    return (new OverviewController)->show()->get_data();
}

it('asks Meilisearch nothing while nothing is configured', function () {
    $meili = (new FakeMeili)->install();

    $data = (new OverviewController)->show()->get_data();

    expect($data['connection'])->toBe(['configured' => false, 'reachable' => false, 'host' => '', 'version' => null])
        ->and($data['indexes'])->toBe([])
        ->and($data['needs_indexation'])->toBeTrue()
        ->and($data['integration']['indexed'])->toBeFalse()
        ->and($data['run'])->toBe(['status' => 'idle'])
        ->and($meili->requests)->toBe([]);
});

it('shows the version, and the size, freshness and state of the indexes searches read', function () {
    $data = overview(new FakeMeili([
        'GET /version' => ['pkgVersion' => '1.15.0'],
        ...indexRoutes('example_test_posts', ['numberOfDocuments' => 12, 'rawDocumentDbSize' => 2048, 'isIndexing' => true]),
    ]));

    expect($data['connection'])->toMatchArray(['configured' => true, 'reachable' => true, 'version' => '1.15.0', 'host' => MEILI])
        ->and($data['indexes'])->toBe([
            ['base' => 'posts', 'name' => 'example_test_posts', 'exists' => true, 'documents' => 12, 'size' => 2048, 'is_indexing' => true, 'updated_at' => '2026-03-04T05:06:07+00:00', 'vectors' => null],
            // Not there yet: no error
            ['base' => 'taxonomies', 'name' => 'example_test_taxonomies', 'exists' => false],
        ]);
});

it('shows why an index could not be read, and no version when it cannot be asked', function () {
    $data = overview(new FakeMeili([
        'GET /indexes/example_test_posts' => [500, ['message' => 'disk full', 'code' => 'internal', 'type' => 'internal', 'link' => '']],
    ]));

    expect($data['connection']['version'])->toBeNull()
        ->and($data['indexes'][0]['exists'])->toBeFalse()
        ->and($data['indexes'][0]['error'])->toContain('disk full');
});

it('counts the documents with vectors of an index with embedders', function () {
    $GLOBALS['filters']['meiliscout/embedders'] = ['posts' => ['default' => ['source' => 'userProvided', 'dimensions' => 3]]];
    Embedders::reset();

    $data = overview(new FakeMeili(indexRoutes('example_test_posts', ['numberOfDocuments' => 12, 'numberOfEmbeddedDocuments' => 9])));

    expect($data['indexes'][0]['vectors'])->toBe(['embedded' => 9, 'embedders' => ['default']])
        ->and($data['indexes'][0]['size'])->toBeNull()
        ->and($data['indexes'][0]['is_indexing'])->toBeFalse();
});

it('summarises the selection, the last indexation and the last operations', function () {
    $GLOBALS['wp_options'] += [
        'meiliscout/indexed_post_types' => ['post', 'page'],
        'meiliscout/indexed_taxonomies' => [],
        'meiliscout/indexed_meta_keys' => ['price'],
        'meiliscout/last_indexing_structure' => ['post_types' => ['post', 'page'], 'taxonomies' => [], 'meta_keys' => ['price'], 'last_indexed' => '2026-01-01 00:00:00'],
        'meiliscout/activity' => array_map(fn (int $i) => ['id' => (string) $i, 'kind' => 'post', 'status' => 'success', 'task' => ['type' => 'post']], range(1, 7)),
    ];

    $data = (new OverviewController)->show()->get_data();

    expect($data['selection'])->toBe(['post_types' => 2, 'taxonomies' => 0, 'meta_keys' => 1])
        ->and($data['needs_indexation'])->toBeFalse()
        ->and($data['integration']['indexed'])->toBeTrue()
        ->and(array_column($data['activity'], 'id'))->toBe(['1', '2', '3', '4', '5'])
        ->and($data['activity'][0])->not->toHaveKey('task')
        ->and($data['migration']['target'])->toBe(array_map(IndexNames::name(...), IndexNames::BASES));
});
