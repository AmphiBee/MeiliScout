<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Integrations;

use Pollora\MeiliScout\Integrations\QueryMonitor\Collector;
use Pollora\MeiliScout\Integrations\QueryMonitor\Output;
use Pollora\MeiliScout\Integrations\QueryMonitor\QueryMonitor;
use Pollora\MeiliScout\Query\QueryLog;

use function Pollora\MeiliScout\Tests\SeoArea\declareQueryMonitor;
use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\printed;
use function Pollora\MeiliScout\Tests\SeoArea\restore;

require_once dirname(__DIR__).'/Listings/Seo/support.php';
require_once __DIR__.'/queryMonitorClasses.php';

function record(array $info, bool $terms = false, bool $main = false, int $found = 0): void
{
    $query = $terms ? new \WP_Term_Query : new \WP_Query;
    if (! $terms) {
        $query->main = $main;
        $query->found_posts = $found;
    }
    // WordPress's queries take the property; the stand-in term query is told to
    set_error_handler(fn (): bool => true, E_DEPRECATED);
    $query->meiliscout = $info;
    restore_error_handler();
    QueryLog::record($query);
}

/**
 * The panel, its collector having processed the queries recorded.
 */
function panel(): Output
{
    $collector = QueryMonitor::registerCollector([])[QueryMonitor::ID];
    $collector->process();
    $GLOBALS['seo_area_collectors'] = [QueryMonitor::ID => $collector];

    return QueryMonitor::registerOutput([])[QueryMonitor::ID];
}

beforeEach(function () {
    isolate();
    declareQueryMonitor();
});
afterEach(function () {
    unset($GLOBALS['seo_area_collectors']);
    restore();
});

it('collects the queries that asked for Meilisearch', function () {
    record(['served' => true], found: 3);

    $collectors = QueryMonitor::registerCollector(['db' => 'theirs']);

    expect(array_keys($collectors))->toBe(['db', 'meiliscout'])
        ->and($collectors['meiliscout'])->toBeInstanceOf(Collector::class)
        ->and($collectors['meiliscout']->id())->toBe('meiliscout')
        ->and($collectors['meiliscout']->get_data()->queries)->toBe([]);

    $collectors['meiliscout']->process();

    expect($collectors['meiliscout']->get_data()->queries)->toBe(QueryLog::entries())->toHaveCount(1);
});

it('adds its panel once its collector exists', function () {
    expect(QueryMonitor::registerOutput(['db' => 'theirs']))->toBe(['db' => 'theirs']);

    $output = panel();

    expect($output)->toBeInstanceOf(Output::class)
        ->and($output->name())->toBe('MeiliScout')
        ->and(wpCalls('add_filter'))->toBe([['qm/output/menus', [$output, 'admin_menu'], 101]]);
});

it('counts the queries in its menu, and those MySQL served', function (array $served, string $title) {
    foreach ($served as $one) {
        record(['served' => $one]);
    }

    expect(panel()->admin_menu(['db' => []]))->toBe(['db' => [], 'meiliscout' => ['title' => $title]]);
})->with([
    'none' => [[], 'MeiliScout (0)'],
    'all served' => [[true, true], 'MeiliScout (2)'],
    'two on MySQL' => [[true, false, false], 'MeiliScout (3, 2 on MySQL)'],
]);

it('says no query asked for Meilisearch', function () {
    $html = printed(fn () => panel()->output());

    expect($html)->toBe('<div><section><p>No query asked for Meilisearch on this page.</p></section></div>');
});

it('shows what was sent to Meilisearch for a query it served, with a curl command', function () {
    $GLOBALS['wp_options']['meiliscout/meili_host'] = 'http://meili.example.test:7700';
    record(['served' => true, 'index' => 'posts', 'params' => ['q' => '</textarea>'], 'time' => 12.34], main: true, found: 7);

    $html = printed(fn () => panel()->output());

    expect($html)->toStartWith('<table><thead><tr><th scope="col">Query</th>')
        ->toContain(
            '<td class="qm-num">1<br><span class="qm-info">main query</span></td>',
            '<td>Meilisearch</td>',
            '<td class="qm-num">7</td>',
            '<td class="qm-num">12.3 ms</td>',
            '<code>posts</code>',
            'http://meili.example.test:7700/indexes/posts/search',
            'Copy as cURL',
        )
        // What a visitor searched is printed, never read as markup
        ->toContain('&lt;/textarea&gt;')
        ->and(substr_count($html, '</textarea>'))->toBe(1)
        ->and($html)->toEndWith('</tbody></table>');
});

it('shows why MySQL served a query, with nothing sent', function () {
    record(['served' => false, 'reason' => 'unsupported_arg:<x>']);
    record(['served' => false, 'reason' => 'sql_filter', 'found' => 4], terms: true);

    $html = printed(fn () => panel()->output());

    expect($html)->toContain(
        '<td class="qm-num">1</td>',
        '<span class="qm-warn">MySQL</span><br><code>unsupported_arg:&lt;x&gt;</code>',
        '<td class="qm-num">2<br><span class="qm-info">get_terms()</span></td>',
        '<td class="qm-num">4</td>',
        '<td class="qm-num"></td><td></td></tr>',
    )->not->toContain('<textarea');
});

/*
 * The panel's data is a class of its own, found by the autoloader from its name.
 * Declared in Collector.php, it existed only once that file had been loaded: in
 * a process where Data is named first, it could not be found. The process
 * below autoloads with the package's own PSR-4 mapping, Query Monitor's base
 * class declared, and nothing else loaded.
 */
it('autoloads its data class by its name, before its collector is loaded', function () {
    $root = dirname(__DIR__, 3);
    $script = tempnam(sys_get_temp_dir(), 'meiliscout-autoload');
    file_put_contents($script, '<?php
        require '.var_export($root.'/vendor/composer/ClassLoader.php', true).';
        $loader = new Composer\Autoload\ClassLoader();
        foreach (json_decode(file_get_contents('.var_export($root.'/composer.json', true).'), true)["autoload"]["psr-4"] as $prefix => $directory) {
            $loader->addPsr4($prefix, '.var_export($root.'/', true).'.$directory);
        }
        $loader->register();
        class QM_Data {}
        echo class_exists(Pollora\MeiliScout\Integrations\QueryMonitor\Data::class) ? "found" : "missing";
        echo class_exists(Pollora\MeiliScout\Integrations\QueryMonitor\Collector::class, false) ? " with its collector" : "";
    ');

    $output = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>&1');
    unlink($script);

    expect($output)->toBe('found');
});
