<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Admin;

use Pollora\MeiliScout\Listings\Admin\SeoRulesController;
use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Listings;

use function Pollora\MeiliScout\Tests\Unit\Admin\forgetClients;
use function Pollora\MeiliScout\Tests\Unit\Admin\freshSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\leaveSite;
use function Pollora\MeiliScout\Tests\Unit\Admin\restoreDb;
use function Pollora\MeiliScout\Tests\Unit\Admin\seoRulesDb;

require_once dirname(__DIR__).'/wordpress.php';
require_once dirname(__DIR__, 2).'/Admin/adminAreaFakes.php';

beforeEach(function () {
    freshSite();
    Languages::use(null);
    DefinitionRegistry::reset();
    $GLOBALS['listings_wordpress'] = true;
    $GLOBALS['wp_options']['meiliscout/indexed_post_types'] = ['post'];
    $this->db = seoRulesDb();

    wpStub('get_locale', 'fr_FR');
    wpStub('get_available_languages', ['de_DE', 'fr_FR']);
    wpStub('sanitize_file_name', fn (string $name) => str_replace(' ', '-', $name));
    wpStub('get_permalink', 'https://example.test/news/');
    $term = new \WP_Term;
    [$term->term_id, $term->name, $term->slug, $term->parent, $term->taxonomy] = [7, 'Honey', 'honey', 3, 'category'];
    wpStub('get_terms', [$term]);
    wpStub('get_term', $term);

    DefinitionRegistry::declare('news', ['post_types' => ['post'], 'route' => ['page' => 12], 'facets' => ['topic' => ['source' => 'taxonomy:category', 'label' => 'Topic']]]);
});

afterEach(function () {
    restoreDb();
    DefinitionRegistry::reset();
    Listings::forget();
    forgetClients();
    $GLOBALS['listings_wordpress'] = false;
    leaveSite();
});

it('lists the listings with the terms their keys may name', function () {
    DefinitionRegistry::declare('broken', ['post_types' => ['unindexed']]);
    DefinitionRegistry::declare('plain', ['post_types' => ['post']]);

    $listings = (new SeoRulesController)->index()->get_data()['listings'];

    expect(array_column($listings, 'id'))->toBe(['news', 'plain'])
        ->and($listings[0]['url'])->toBe('https://example.test/news/')
        ->and($listings[1]['url'])->toBeNull()
        ->and($listings[0]['depth'])->toBe(2)
        ->and($listings[0]['facets'])->toBe([[
            'key' => 'topic',
            'label' => 'Topic',
            'taxonomy' => 'category',
            'terms' => [['id' => 7, 'name' => 'Honey', 'slug' => 'honey', 'parent' => 3]],
        ]])
        ->and(wpCalls('get_terms')[0][0])->toBe(['taxonomy' => 'category', 'hide_empty' => false, 'number' => 200, 'orderby' => 'name']);
});

it('offers no term when WordPress cannot list them', function () {
    wpStub('get_terms', new \WP_Error('invalid_taxonomy'));

    expect((new SeoRulesController)->index()->get_data()['listings'][0]['facets'][0]['terms'])->toBe([]);
});

it('lists the rules with their key in words, or as written when the listing is gone', function () {
    $this->db->add('news', 'fr_FR', 'topic=7', ['title' => 'Honey news']);
    $this->db->add('gone', '', 'topic=7');

    $data = (new SeoRulesController)->index()->get_data();

    expect($data['rules'][0])->toMatchArray(['id' => 1, 'listing' => 'news', 'locale' => 'fr_FR', 'key' => 'topic=7', 'key_label' => 'Topic: Honey', 'title' => 'Honey news', 'updated_at' => '2026-01-02 03:04:05'])
        ->and($data['rules'][1]['key_label'])->toBe('topic=7')
        ->and($data['locale'])->toBe('fr_FR')
        ->and($data['locales'])->toBe(['fr_FR', 'de_DE', 'en_US'])
        ->and($data['languages'])->toBe([]);
});

it('saves a rule and answers with the rules', function () {
    $request = new \WP_REST_Request(['listing' => 'news', 'key' => 'topic=7', 'title' => 'Honey news']);

    $data = (new SeoRulesController)->save($request)->get_data();

    expect(array_column($data['rules'], 'title'))->toBe(['Honey news'])
        ->and($this->db->rows[1]['rule_key'])->toBe('topic=7');
});

it('refuses a rule that cannot be saved, with the reason', function (array $input, bool $refused, string $message) {
    $this->db->refuses = $refused;

    $response = (new SeoRulesController)->save(new \WP_REST_Request($input));

    expect($response->get_error_code())->toBe('meiliscout_seo_rule')
        ->and($response->get_error_message())->toBe($message)
        ->and($response->get_error_data())->toBe(['status' => 400])
        ->and($this->db->rows)->toBe([]);
})->with([
    'an unknown listing' => [['listing' => 'nope', 'title' => 'T'], false, 'No valid listing "nope".'],
    'the database' => [['listing' => 'news', 'title' => 'T'], true, 'The rule could not be saved.'],
]);

it('deletes the rule of the URL', function () {
    $this->db->add('news', 'fr_FR');
    $this->db->add('news', 'de_DE');

    $data = (new SeoRulesController)->delete(new \WP_REST_Request(['id' => '1']))->get_data();

    expect(array_column($data['rules'], 'id'))->toBe([2]);
});

it('copies a rule and says where, along with the rules', function () {
    $this->db->add('news', 'fr_FR');

    $data = (new SeoRulesController)->duplicate(new \WP_REST_Request(['id' => '1']))->get_data();

    expect($data['duplicated'])->toBe(['created' => [], 'skipped' => []])
        ->and($data['rules'])->toHaveCount(1);
});

it('says why a rule cannot be copied', function () {
    $response = (new SeoRulesController)->duplicate(new \WP_REST_Request(['id' => '9']));

    expect($response->get_error_code())->toBe('meiliscout_seo_rule')
        ->and($response->get_error_message())->toBe('No such rule.')
        ->and($response->get_error_data())->toBe(['status' => 400]);
});

it('exports every rule, or one listing\'s, as a CSV file', function (string $listing, string $filename, int $lines) {
    $this->db->add('news', '', '', ['title' => 'One']);
    $this->db->add('other list', '', '', ['title' => 'Two']);

    $data = (new SeoRulesController)->export(new \WP_REST_Request(['listing' => $listing]))->get_data();

    expect($data['filename'])->toBe($filename)
        ->and(explode("\n", trim($data['csv'])))->toHaveCount($lines)
        ->and($data['csv'])->toStartWith('listing,locale,key,title');
})->with([
    'all' => ['', 'meiliscout-seo-rules.csv', 3],
    'one listing' => ['other list', 'meiliscout-seo-rules-other-list.csv', 2],
]);

it('imports a CSV, or only checks it', function (bool $dryRun, int $saved) {
    $data = (new SeoRulesController)->import(new \WP_REST_Request(['csv' => "listing,title\nnews,Hello\n", 'dry_run' => $dryRun]))->get_data();

    expect($data['report'])->toBe(['created' => 1, 'updated' => 0, 'errors' => []])
        ->and($this->db->rows)->toHaveCount($saved)
        ->and($data['rules'])->toHaveCount($saved);
})->with(['a dry run' => [true, 0], 'for real' => [false, 1]]);

it('previews only the pages of this site', function (string $url) {
    $response = (new SeoRulesController)->preview(new \WP_REST_Request(['url' => $url]));

    expect($response->get_error_message())->toBe('The URL must be a page of this site.')
        ->and($response->get_error_data())->toBe(['status' => 400]);
})->with(['https://other.example.test/news/', 'news/']);

it('says when no listing has the URL', function (string $url) {
    $response = (new SeoRulesController)->preview(new \WP_REST_Request(['url' => $url]));

    expect($response->get_error_code())->toBe('meiliscout_seo_preview')
        ->and($response->get_error_message())->toStartWith('No listing has this URL')
        ->and($response->get_error_data())->toBe(['status' => 400]);
})->with(['/elsewhere/', 'https://example.test/elsewhere/']);

it('previews what a listing\'s URL tells search engines', function () {
    wpStub('get_the_title', 'News');

    $data = (new SeoRulesController)->preview(new \WP_REST_Request(['url' => '/news/']))->get_data();

    expect($data)->toMatchArray(['listing' => 'news', 'state_url' => 'https://example.test/news/', 'not_found' => false]);
});
