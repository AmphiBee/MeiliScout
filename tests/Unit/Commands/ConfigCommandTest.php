<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Commands;

use Pollora\MeiliScout\Commands\ConfigCommand;

use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;

require_once dirname(__DIR__).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $this->file = (string) tempnam(sys_get_temp_dir(), 'ms-config-');
});

afterEach(function () {
    is_file($this->file) && unlink($this->file);
    leaveSite();
});

function document(string $file, array $sections): array
{
    file_put_contents($file, json_encode(['meiliscout_export' => 1, 'sections' => $sections]));

    return [$file];
}

function importConfig(array $args, array $options = []): void
{
    (new ConfigCommand)->import($args, $options);
}

/**
 * @return list<string>
 */
function said(string $method): array
{
    return array_column(wpCalls("WP_CLI::{$method}"), 0);
}

it('writes the chosen sections to a file', function () {
    (new ConfigCommand)->export([$this->file], ['sections' => ' queries, indexing ,']);

    $document = json_decode((string) file_get_contents($this->file), true);

    expect(array_keys($document['sections']))->toBe(['indexing', 'queries'])
        ->and(said('success'))->toBe(["2 section(s) written to {$this->file}."]);
});

it('prints the export when no file is given', function () {
    ob_start();
    (new ConfigCommand)->export([], ['sections' => 'indexing']);
    $printed = (string) ob_get_clean();

    expect(json_decode($printed, true)['sections']['indexing']['post_types'])->toBe(['post'])
        ->and(said('success'))->toBe([]);
});

it('refuses unknown sections', function (string $command) {
    $args = document($this->file, ['queries' => []]);

    expect(fn () => (new ConfigCommand)->{$command}($args, [$command === 'export' ? 'sections' : 'only' => 'queries,secrets']))
        ->toThrow(\RuntimeException::class, 'Unknown section "secrets". Known: indexing, queries, listings, seo_rules, embedders.');
})->with(['export', 'import']);

it('says when it cannot write the export', function () {
    $path = $this->file.'/nowhere.json';

    // PHP warns before the command reports it
    set_error_handler(fn (): bool => true);

    try {
        expect(fn () => (new ConfigCommand)->export([$path], []))->toThrow(\RuntimeException::class, "Cannot write {$path}.");
    } finally {
        restore_error_handler();
    }
});

it('refuses a file it cannot read or that is not an export', function (?string $content, string $message) {
    $content === null ? unlink($this->file) : file_put_contents($this->file, $content);

    expect(fn () => importConfig([$this->file]))->toThrow(\RuntimeException::class, $message);
})->with(['missing' => [null, 'Cannot read'], 'something else' => ['{}', 'export']]);

it('writes nothing without --apply, and says an indexation will be needed', function () {
    importConfig(document($this->file, ['indexing' => ['post_types' => ['page']]]));

    expect($GLOBALS['wp_options']['meiliscout/indexed_post_types'])->toBe(['post'])
        ->and(said('success'))->toBe(['Dry run: nothing was written. Run again with --apply to write it. The index will need a full indexation.'])
        ->and(implode("\n", said('log')))->toContain('(indexing): ')->toContain('post -> page');
});

it('writes with --apply, and says to index again', function () {
    importConfig(document($this->file, ['indexing' => ['post_types' => ['page']]]), ['apply' => true]);

    expect($GLOBALS['wp_options']['meiliscout/indexed_post_types'])->toBe(['page'])
        ->and(said('success'))->toBe(['Imported: indexing.'])
        ->and(said('warning'))->toContain('What is indexed changed: run `wp meiliscout index` (or add --reindex) to rebuild the index.')
        ->and(wpCalls('WP_CLI::runcommand'))->toBe([]);
});

it('indexes again with --reindex', function () {
    importConfig(document($this->file, ['indexing' => ['post_types' => ['page']]]), ['apply' => true, 'reindex' => true]);

    expect(wpCalls('WP_CLI::runcommand'))->toBe([['meiliscout index']]);
});

it('asks no indexation when what is indexed does not change', function () {
    importConfig(document($this->file, ['queries' => ['http_timeout' => 30]]), ['apply' => true, 'reindex' => true]);

    expect($GLOBALS['wp_options']['meiliscout/http_timeout'])->toBe(30)
        ->and(wpCalls('WP_CLI::runcommand'))->toBe([])
        ->and(said('warning'))->toBe([]);
});

it('imports only the sections of --only', function () {
    importConfig(document($this->file, ['indexing' => ['post_types' => ['page']], 'queries' => ['http_timeout' => 30]]), ['only' => 'queries', 'apply' => true]);

    expect(said('success'))->toBe(['Imported: queries.'])
        ->and($GLOBALS['wp_options']['meiliscout/indexed_post_types'])->toBe(['post']);
});

it('has nothing to do on a site that already has the configuration', function () {
    importConfig(document($this->file, ['indexing' => ['post_types' => ['post']]]), ['apply' => true]);

    expect(said('success'))->toBe(['Nothing to change: this site already has this configuration.']);
});

it('refuses with --strict a file that raises warnings', function () {
    $args = document($this->file, ['queries' => ['http_timeout' => 30, 'unknown' => 1]]);

    expect(fn () => importConfig($args, ['strict' => true, 'apply' => true]))->toThrow(\RuntimeException::class, 'Refused: --strict')
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/http_timeout')
        ->and(said('warning'))->not->toBe([]);
});

it('writes nothing from a file with errors', function () {
    $args = document($this->file, ['indexing' => 'everything', 'queries' => ['http_timeout' => 30]]);

    expect(fn () => importConfig($args, ['apply' => true]))->toThrow(\RuntimeException::class, 'The file has errors, nothing was written.')
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/http_timeout');
});

it('shows booleans, empty values, lists and maps as a person reads them', function (mixed $value, string $shown) {
    $show = \Closure::bind(fn (mixed $v): string => $this->show($v), new ConfigCommand, ConfigCommand::class);

    expect($show($value))->toBe($shown);
})->with([
    'on' => [true, 'on'],
    'off' => [false, 'off'],
    'null' => [null, '(none)'],
    'empty string' => ['', '(none)'],
    'empty list' => [[], '(none)'],
    'list' => [['a', 2], 'a, 2'],
    'list of maps' => [[['a' => 1]], '{"a":1}'],
    'map' => [['é' => '/x'], '{"é":"/x"}'],
    'number' => [0, '0'],
]);
