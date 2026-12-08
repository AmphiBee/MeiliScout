<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Config\Portability;

use Pollora\MeiliScout\Config\Portability\SectionPlan;
use Pollora\MeiliScout\Config\Portability\Sections\EmbeddersSection;
use Pollora\MeiliScout\Config\Portability\Sections\ListingsSection;
use Pollora\MeiliScout\Config\Portability\Sections\QueriesSection;
use Pollora\MeiliScout\Config\Portability\Sections\SeoRulesSection;
use Pollora\MeiliScout\Config\Portability\Transfer;
use Pollora\MeiliScout\Embedders\Embedders;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;

use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\restoreDb;
use function Pollora\MeiliScout\Tests\Unit\Admin\seoRulesDb;

require_once dirname(__DIR__, 2).'/Listings/wordpress.php';
require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    Embedders::reset();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
});

afterEach(function () {
    Embedders::reset();
    restoreDb();
    leaveSite();
});

/**
 * The rules table of a site with the listings module on.
 */
function rulesSite(): object
{
    $GLOBALS['wp_options']['meiliscout/listings_enabled'] = true;
    DefinitionRegistry::declare('news', ['post_types' => ['post']]);

    return seoRulesDb();
}

it('refuses a query setting of the wrong kind and keeps nothing of it', function (string $field, mixed $value, string $message) {
    $plan = (new QueriesSection)->plan([$field => $value]);

    expect($plan->errors)->toHaveCount(1)
        ->and($plan->errors[0])->toContain($message)
        ->and($plan->data)->not->toHaveKey($field)
        ->and($plan->rows)->toBe([]);
})->with([
    'switches' => ['query_integration', 'all', 'must be a list of switches'],
    'a number' => ['max_total_hits', 0, 'must be a positive whole number'],
    'a timeout' => ['http_timeout', 'soon', 'must be a positive whole number'],
]);

it('ignores a switch this version does not have, and says so', function () {
    $plan = (new QueriesSection)->plan(['query_integration' => ['search' => true, 'telepathy' => true]]);

    expect($plan->warnings)->toHaveCount(1)
        ->and($plan->warnings[0])->toContain('telepathy')
        ->and($plan->data['query_integration'])->toHaveKey('search')->not->toHaveKey('telepathy');
});

it('imports the public URL only on request, and only a URL', function () {
    $file = ['environment' => ['public_host' => 'https://search.example.test/']];

    $left = (new ListingsSection)->plan($file);
    $taken = (new ListingsSection)->plan($file, ['include_env' => true]);
    $refused = (new ListingsSection)->plan(['environment' => ['public_host' => 'nowhere']], ['include_env' => true]);

    expect($left->data)->not->toHaveKey('public_host')
        ->and($left->warnings[0])->toContain('imported on request only')
        ->and($taken->data['public_host'])->toBe('https://search.example.test')
        ->and($refused->errors)->toBe(['The public URL of Meilisearch is not a valid URL.']);
});

it('ignores listing settings and colors it does not know', function () {
    $plan = (new ListingsSection)->plan(['shiny' => true, 'colors' => ['accent' => 'url(x)']]);

    expect($plan->warnings)->toHaveCount(2)
        ->and($plan->warnings[0])->toContain('shiny')
        ->and($plan->warnings[1])->toContain('accent')
        ->and((array) $plan->data['colors'])->toBe([]);
});

it('never writes embedders, and warns when the file declares others', function () {
    $GLOBALS['filters']['meiliscout/embedders'] = ['posts' => ['default' => ['source' => 'userProvided', 'dimensions' => 3]]];
    $section = new EmbeddersSection;

    $same = $section->plan($section->export(false));
    $other = $section->plan(['posts' => ['another' => ['source' => 'userProvided']]]);
    $options = $GLOBALS['wp_options'];
    $section->apply($other);

    expect($section->summary())->toBe('1 embedder, declared in code')
        ->and($section->unavailable())->toBeNull()
        ->and($same->warnings)->toBe([])
        ->and($same->rows[0]['status'])->toBe(SectionPlan::UNCHANGED)
        ->and($other->warnings[0])->toContain('declared in code')
        ->and($other->rows[0])->toMatchArray(['before' => ['default'], 'after' => ['another'], 'status' => SectionPlan::WARNING])
        ->and($GLOBALS['wp_options'])->toBe($options);
});

it('exports the SEO rules as the CSV the rules screen reads', function () {
    rulesSite()->add('news', '', '', ['title' => 'All news']);
    $section = new SeoRulesSection;

    expect($section->unavailable())->toBeNull()
        ->and($section->summary())->toBe('1 rule')
        ->and($section->export(false)['format'])->toBe('csv')
        ->and($section->export(false)['data'])->toStartWith('listing,')->toContain('All news');
});

it('plans the rules to create without writing them, then writes them', function () {
    $db = rulesSite();
    $section = new SeoRulesSection;

    $plan = $section->plan(['format' => 'csv', 'data' => "listing,title\nnews,All news\nnothing,Lost\n"]);

    expect($db->rows)->toBe([])
        ->and($plan->rows[0])->toMatchArray(['after' => 1, 'status' => SectionPlan::CHANGED])
        ->and($plan->warnings)->toHaveCount(1)
        ->and($plan->warnings[0])->toStartWith('Line 3 skipped: ');

    $section->apply($plan);

    expect($db->rows)->toHaveCount(1)
        ->and($db->rows[1]['listing'])->toBe('news');
});

it('has nothing to import from the rules the site already has', function () {
    rulesSite()->add('news', '', '', ['title' => 'All news']);
    $section = new SeoRulesSection;

    $plan = $section->plan($section->export(false));

    expect(array_column($plan->rows, 'status'))->toBe([SectionPlan::UNCHANGED, SectionPlan::UNCHANGED]);
});

it('refuses SEO rules that are not CSV text', function (array $data) {
    rulesSite();

    expect((new SeoRulesSection)->plan($data)->errors)->toBe(['The SEO rules must be given as CSV text.']);
})->with([
    'another format' => [['format' => 'xml', 'data' => '']],
    'no text' => [['format' => 'csv', 'data' => ['news']]],
]);

it('skips the SEO rules while the listings module is off', function () {
    $plan = (new SeoRulesSection)->plan(['format' => 'csv', 'data' => "listing\nnews\n"]);

    expect($plan->skipped)->toBe('The front listings module is off.')
        ->and($plan->rows)->toBe([]);
});

it('warns of a section asked for that the file does not have', function () {
    $plan = Transfer::plan(['sections' => ['queries' => []]], ['only' => ['queries', 'listings']]);

    expect($plan->warnings)->toContain('The file has no section “listings”.');
});
