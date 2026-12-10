<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Admin;

use Pollora\MeiliScout\Admin\Rest\ConfigController;
use Pollora\MeiliScout\Config\Portability\Transfer;

require_once __DIR__.'/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    wpStub('sanitize_file_name', fn (string $name) => $name);
    wpStub('wp_generate_password', 'previewToken123');
    wpStub('delete_transient', function (string $key) {
        unset($GLOBALS['transients'][$key]);
    });
    $GLOBALS['current_user_id'] = 4;
});

afterEach(function () {
    leaveSite();
    unset($GLOBALS['current_user_id']);
});

function exportFile(array $sections): string
{
    return (string) json_encode(['meiliscout_export' => 1, 'sections' => $sections]);
}

function previewImport(array $params): mixed
{
    return (new ConfigController)->preview(new \WP_REST_Request($params));
}

function applyImport(array $params): mixed
{
    return (new ConfigController)->apply(new \WP_REST_Request($params));
}

it('lists the sections, with why one cannot travel', function () {
    $data = (new ConfigController)->sections()->get_data();
    $sections = array_column($data['sections'], null, 'key');

    expect($data['max_bytes'])->toBe(1048576)
        ->and(array_keys($sections))->toBe(['indexing', 'queries', 'listings', 'seo_rules', 'embedders'])
        ->and($sections['indexing']['unavailable'])->toBeNull()
        ->and($sections['indexing']['summary'])->toBe('1 type · 0 taxonomies · 0 fields')
        ->and($sections['seo_rules'])->toBe(['key' => 'seo_rules', 'label' => 'SEO rules', 'summary' => '', 'unavailable' => 'The front listings module is off.']);
});

it('names the exported file after the site and the day', function () {
    $data = (new ConfigController)->export(new \WP_REST_Request([]))->get_data();

    expect($data['filename'])->toBe('meiliscout-example.test-'.gmdate('Y-m-d').'.json')
        ->and(array_keys($data['document']['sections']))->toBe(['indexing', 'queries', 'listings']);
});

it('exports the chosen sections, with the server values when asked', function () {
    $GLOBALS['wp_options']['meiliscout/listings_public_host'] = 'https://search.example.test';

    $data = (new ConfigController)->export(new \WP_REST_Request(['sections' => ['listings', 12], 'include_env' => true]))->get_data();

    expect(array_keys($data['document']['sections']))->toBe(['listings'])
        ->and($data['document']['sections']['listings']['environment'])->toBe(['public_host' => 'https://search.example.test']);
});

it('refuses a preview without a file, or of something else', function (array $params, string $code, int $status) {
    $response = previewImport($params);

    expect($response->get_error_code())->toBe($code)
        ->and($response->get_error_data())->toBe(['status' => $status])
        ->and($GLOBALS['transients'])->toBe([]);
})->with([
    'no file' => [[], 'meiliscout_no_file', 400],
    'not an export' => [['file' => '{}'], 'meiliscout_not_an_export', 400],
    'too large' => [['file' => str_repeat(' ', Transfer::MAX_BYTES + 1)], 'meiliscout_too_large', 413],
]);

it('previews without writing, and keeps the file for its user', function () {
    $options = $GLOBALS['wp_options'];

    $data = previewImport(['file' => exportFile(['indexing' => ['post_types' => ['page']]])])->get_data();

    expect($data['token'])->toBe('previewToken123')
        ->and($data['applicable'])->toBeTrue()
        ->and($data['reindex'])->toBeTrue()
        ->and($GLOBALS['wp_options'])->toBe($options)
        ->and(array_keys($GLOBALS['transients']))->toBe(['meiliscout_import_4_previewToken123'])
        ->and(wpCalls('set_transient')[0][2])->toBe(900);
});

it('applies what was previewed, once', function () {
    previewImport(['file' => exportFile(['indexing' => ['post_types' => ['page']], 'queries' => ['http_timeout' => 30]])]);

    $data = applyImport(['token' => 'previewToken123'])->get_data();

    expect($data)->toBe(['applied' => ['indexing', 'queries'], 'reindex' => true])
        ->and($GLOBALS['wp_options']['meiliscout/indexed_post_types'])->toBe(['page'])
        ->and($GLOBALS['wp_options']['meiliscout/http_timeout'])->toBe(30)
        ->and(applyImport(['token' => 'previewToken123'])->get_error_code())->toBe('meiliscout_expired');
});

it('applies only the sections chosen, and asks no indexation for them', function () {
    previewImport(['file' => exportFile(['indexing' => ['post_types' => ['page']], 'queries' => ['http_timeout' => 30]])]);

    $data = applyImport(['token' => 'previewToken123', 'sections' => ['queries']])->get_data();

    expect($data)->toBe(['applied' => ['queries'], 'reindex' => false])
        ->and($GLOBALS['wp_options']['meiliscout/indexed_post_types'])->toBe(['post']);
});

it('keeps the options of the preview when applying', function () {
    previewImport(['file' => exportFile(['queries' => ['http_timeout' => 30, 'unknown' => 1]]), 'strict' => true]);

    $response = applyImport(['token' => 'previewToken123']);

    expect($response->get_error_code())->toBe('meiliscout_not_applicable')
        ->and($response->get_error_data())->toBe(['status' => 409])
        ->and($GLOBALS['wp_options'])->not->toHaveKey('meiliscout/http_timeout');
});

it('does not apply the preview of another user', function () {
    previewImport(['file' => exportFile(['queries' => ['http_timeout' => 30]])]);
    $GLOBALS['current_user_id'] = 5;

    $response = applyImport(['token' => 'previewToken123']);

    expect($response->get_error_code())->toBe('meiliscout_expired')
        ->and($response->get_error_data())->toBe(['status' => 410]);
});

it('has nothing to apply without a token', function () {
    expect(applyImport([])->get_error_code())->toBe('meiliscout_expired');
});
