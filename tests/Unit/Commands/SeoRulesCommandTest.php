<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Commands;

use Pollora\MeiliScout\Commands\SeoRulesCommand;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;

use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\restoreDb;
use function Pollora\MeiliScout\Tests\Unit\Admin\seoRulesDb;

require_once dirname(__DIR__).'/Listings/wordpress.php';
require_once dirname(__DIR__).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $this->db = seoRulesDb();
    $this->file = (string) tempnam(sys_get_temp_dir(), 'ms-rules-');
    DefinitionRegistry::declare('news', ['post_types' => ['post']]);
});

afterEach(function () {
    is_file($this->file) && unlink($this->file);
    restoreDb();
    leaveSite();
});

/**
 * @return list<string>
 */
function answered(string $method): array
{
    return array_column(wpCalls("WP_CLI::{$method}"), 0);
}

it('lists the rules, marking the ones for every language and every page', function () {
    $this->db->add('news', '', '', ['title' => 'All news']);
    $this->db->add('shop', 'fr_FR', 'topic=7');

    (new SeoRulesCommand)->list([], []);
    [$format, $rows] = wpCalls('WP_CLI\Utils\format_items')[0];

    expect($format)->toBe('table')
        ->and($rows[0])->toBe(['id' => 1, 'listing' => 'news', 'locale' => '*', 'key' => '-', 'title' => 'All news', 'description' => ''])
        ->and($rows[1])->toMatchArray(['locale' => 'fr_FR', 'key' => 'topic=7']);
});

it('lists the rules of one listing in the format asked', function () {
    $this->db->add('news');
    $this->db->add('shop');

    (new SeoRulesCommand)->list([], ['listing' => 'shop', 'format' => 'csv']);
    [$format, $rows] = wpCalls('WP_CLI\Utils\format_items')[0];

    expect($format)->toBe('csv')->and(array_column($rows, 'listing'))->toBe(['shop']);
});

it('prints the rules as CSV, or writes them to a file', function () {
    $this->db->add('news', '', '', ['title' => 'All news']);

    (new SeoRulesCommand)->export([], []);
    (new SeoRulesCommand)->export([$this->file], []);

    expect(answered('line')[0])->toStartWith('listing,')->toContain('All news')->not->toEndWith("\n")
        ->and(file_get_contents($this->file))->toBe(answered('line')[0]."\n")
        ->and(answered('success'))->toBe(["Rules written to {$this->file}."]);
});

it('imports a CSV, and only says what it would do with --dry-run', function (array $options, string $message, int $saved) {
    file_put_contents($this->file, "listing,title\nnews,All news\n");

    (new SeoRulesCommand)->import([$this->file], $options);

    expect(answered('success'))->toBe([$message])
        ->and($this->db->rows)->toHaveCount($saved);
})->with([
    'saved' => [[], '1 created, 0 replaced, 0 with errors.', 1],
    'dry run' => [['dry-run' => true], '1 created, 0 replaced, 0 with errors (dry run, nothing saved).', 0],
]);

it('warns of each line it skips and fails', function () {
    file_put_contents($this->file, "listing,title\nnothing,Lost\nnews,All news\n");

    expect(fn () => (new SeoRulesCommand)->import([$this->file], []))->toThrow(\RuntimeException::class, '1 created, 0 replaced, 1 with errors.')
        ->and(answered('warning')[0])->toStartWith('Line 2: ')
        ->and($this->db->rows)->toHaveCount(1);
});

it('says when the CSV cannot be read', function () {
    unlink($this->file);
    set_error_handler(fn (): bool => true);

    try {
        expect(fn () => (new SeoRulesCommand)->import([$this->file], []))->toThrow(\RuntimeException::class, "Cannot read {$this->file}.");
    } finally {
        restore_error_handler();
    }
});

it('deletes the rules named and warns of the unknown ones', function () {
    $id = $this->db->add('news');

    (new SeoRulesCommand)->delete([(string) $id, '99']);

    expect(answered('log'))->toBe(["Rule {$id} deleted."])
        ->and(answered('warning'))->toBe(['No rule 99.'])
        ->and($this->db->rows)->toBe([]);
});

it('warns of a rule it cannot duplicate and goes on', function () {
    $every = $this->db->add('news', '');

    (new SeoRulesCommand)->duplicate(['99', (string) $every]);

    expect(answered('warning'))->toBe(['Rule 99: No such rule.', "Rule {$every}: This rule is for every language already."]);
});

it('says in which languages a rule was created', function () {
    $id = $this->db->add('news', 'fr_FR');

    (new SeoRulesCommand)->duplicate([(string) $id]);

    expect(answered('log'))->toBe(["Rule {$id}: created in no language."]);
});

it('refuses to preview a URL no listing serves', function () {
    expect(fn () => (new SeoRulesCommand)->preview(['https://example.test/elsewhere/'], []))->toThrow(\RuntimeException::class, 'No listing has this URL as its page');
});
