<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Seo;

use Pollora\MeiliScout\Listings\Seo\DuplicateSeoRuleException;
use Pollora\MeiliScout\Listings\Seo\SeoRule;
use Pollora\MeiliScout\Listings\Seo\SeoRuleNotSavedException;
use Pollora\MeiliScout\Listings\Seo\SeoRules;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\restore;

use Pollora\MeiliScout\Tests\SeoArea\RulesTable;

use function Pollora\MeiliScout\Tests\SeoArea\rulesTable;

require_once __DIR__.'/support.php';

beforeEach(fn () => isolate());
afterEach(fn () => restore());

it('creates the table once, with one rule per listing, language and key', function () {
    $GLOBALS['wpdb'] = new RulesTable;

    SeoRules::install();
    SeoRules::install();

    expect(wpCalls('dbDelta'))->toHaveCount(1)
        ->and(wpCalls('dbDelta')[0][0])->toContain('CREATE TABLE wp_meiliscout_seo_rules (', 'UNIQUE KEY listing_locale_key (listing,locale,rule_key)', 'PRIMARY KEY  (id)', ') DEFAULT CHARACTER SET utf8mb4;')
        ->and(SeoRules::installed())->toBeTrue();
});

it('reads and deletes nothing before the table exists', function () {
    $table = $GLOBALS['wpdb'] = new RulesTable;
    $table->add(1, 'projects', '', '', ['title' => 'T']);

    expect(SeoRules::find('projects', 'fr_FR', ['']))->toBeNull()
        ->and(SeoRules::all())->toBe([])
        ->and(SeoRules::get(1))->toBeNull()
        ->and(SeoRules::delete(1))->toBeFalse()
        ->and($table->sql)->toBe([])
        ->and($table->rows)->toHaveCount(1);
});

it('asks for the most specific key of a view, in its language before every language\'s', function () {
    $table = rulesTable();

    SeoRules::find('projects', 'fr_FR', ['category=3', 'category=*']);

    expect($table->sql[0])->toBe("SELECT * FROM wp_meiliscout_seo_rules WHERE listing = 'projects' AND locale IN ('fr_FR', '') AND rule_key IN ('category=3','category=*') ORDER BY specificity DESC, locale = '' ASC LIMIT 1");
});

it('asks nothing for a view without keys', function () {
    $table = rulesTable();

    expect(SeoRules::find('projects', 'fr_FR', []))->toBeNull()
        ->and($table->sql)->toBe([]);
});

it('reads a rule from its row, questions without an answer dropped', function () {
    rulesTable()->add(4, 'projects', 'fr_FR', 'category=3', [
        'title' => 'T', 'description' => 'D', 'h1' => 'H', 'intro' => 'I',
        'faq' => [['question' => 'Q', 'answer' => 'A'], ['question' => 'Alone']],
    ], 2);

    expect(SeoRules::get(4))->toEqual(new SeoRule('projects', 'fr_FR', 'category=3', 2, 'T', 'D', 'H', 'I', [['question' => 'Q', 'answer' => 'A']], 4, '2026-01-02 03:04:05'))
        ->and(SeoRules::get(5))->toBeNull();
});

it('reads a row whose fields are not JSON as an empty rule', function () {
    $table = rulesTable();
    $table->add(4, 'projects', '', '', []);
    $table->rows[4]['fields'] = '{oops';

    expect(SeoRules::get(4)?->fields())->toBe(['title' => '', 'description' => '', 'h1' => '', 'intro' => '', 'faq' => []]);
});

it('lists the rules, all of them or a listing\'s, by listing, language and specificity', function () {
    $table = rulesTable();
    $table->add(1, 'projects', '', '', []);
    $table->add(2, 'news', '', '', []);

    expect(array_column(SeoRules::all(), 'id'))->toBe([1, 2])
        ->and(array_column(SeoRules::all('news'), 'id'))->toBe([2])
        ->and($table->sql[0])->toBe('SELECT * FROM wp_meiliscout_seo_rules ORDER BY listing, locale, specificity, rule_key')
        ->and($table->sql[1])->toBe("SELECT * FROM wp_meiliscout_seo_rules WHERE listing = 'news' ORDER BY listing, locale, specificity, rule_key");
});

it('adds a rule, its specificity from its key, its fields in JSON', function () {
    $table = rulesTable();

    $saved = SeoRules::save(new SeoRule('projects', 'fr_FR', 'category=3|tag=*', title: 'Été / hiver'));

    expect($saved->id)->toBe(1)
        ->and($saved->title)->toBe('Été / hiver')
        ->and($saved->specificity)->toBe(2)
        ->and($table->rows[1]['fields'])->toBe('{"title":"Été / hiver","description":"","h1":"","intro":"","faq":[]}')
        ->and($table->rows[1]['created_at'])->toBe($table->rows[1]['updated_at'])
        ->and(wpCalls('delete_transient'))->toBe([['meiliscout_listings_sitemap']]);
});

it('replaces the rule of the same listing, language and key', function () {
    $table = rulesTable();
    $table->add(7, 'projects', 'fr_FR', 'category=3', ['title' => 'Old']);

    $saved = SeoRules::save(new SeoRule('projects', 'fr_FR', 'category=3', title: 'New'));

    expect($saved->id)->toBe(7)
        ->and($saved->title)->toBe('New')
        ->and($table->rows)->toHaveCount(1);
});

it('moves a rule saved with its id to another key', function () {
    $table = rulesTable();
    $table->add(7, 'projects', 'fr_FR', 'category=3', ['title' => 'Old']);

    $saved = SeoRules::save(new SeoRule('projects', 'fr_FR', 'category=*', title: 'Moved', id: 7));

    expect([$saved->id, $saved->key])->toBe([7, 'category=*'])
        ->and($table->rows)->toHaveCount(1);
});

it('refuses to give a rule the language and key of another', function () {
    $table = rulesTable();
    $table->add(7, 'projects', 'fr_FR', 'category=3', ['title' => 'Seven']);
    $table->add(8, 'projects', 'fr_FR', 'category=*', ['title' => 'Eight']);

    expect(fn () => SeoRules::save(new SeoRule('projects', 'fr_FR', 'category=3', title: 'Clash', id: 8)))
        ->toThrow(DuplicateSeoRuleException::class, 'Another rule of this listing already has this language and these facets.')
        ->and($table->rows[7]['fields'])->toContain('Seven')
        ->and($table->rows[8]['rule_key'])->toBe('category=*');
});

it('says what the database said when it refuses a rule', function (string $error, string $message, ?int $id) {
    $table = rulesTable();
    $table->refuses = true;
    $table->last_error = $error;

    expect(fn () => SeoRules::save(new SeoRule('projects', '', '', title: 'T', id: $id)))
        ->toThrow(SeoRuleNotSavedException::class, $message)
        ->and(wpCalls('delete_transient'))->toBe([]);
})->with([
    'inserting, with a reason' => ['Disk full', 'Disk full', null],
    'updating, without' => ['', 'The rule could not be saved.', 3],
]);

it('fails when the rule saved cannot be read back', function () {
    rulesTable();

    expect(fn () => SeoRules::save(new SeoRule('projects', '', '', title: 'T', id: 99)))->toThrow(SeoRuleNotSavedException::class);
});

it('deletes a rule, and forgets the sitemap\'s views', function () {
    $table = rulesTable();
    $table->add(7, 'projects', '', '', []);

    expect(SeoRules::delete(7))->toBeTrue()
        ->and(SeoRules::delete(7))->toBeFalse()
        ->and($table->rows)->toBe([])
        ->and(wpCalls('delete_transient'))->toContain(['meiliscout_listings_sitemap']);
});

it('keeps the questions that have both a question and an answer', function (mixed $input, array $expected) {
    expect(SeoRule::faqFrom($input))->toBe($expected);
})->with([
    'pairs, trimmed' => [[['question' => ' Q ', 'answer' => "A\n"]], [['question' => 'Q', 'answer' => 'A']]],
    'a half pair' => [[['question' => 'Q', 'answer' => '  '], ['answer' => 'A']], []],
    'JSON' => ['[{"question":"Q","answer":"A"}]', [['question' => 'Q', 'answer' => 'A']]],
    'an empty string' => ['', []],
    'not JSON' => ['Q?', []],
    'not pairs' => [['Q', 'A'], []],
    'nothing' => [null, []],
]);

it('replaces the fields an input gives, and keeps the others', function () {
    $rule = new SeoRule('projects', 'fr_FR', 'category=3', 2, 'T', 'D', 'H', 'I', [['question' => 'Q', 'answer' => 'A']], 4, 'then');

    $changed = $rule->withFields(['title' => ' New ', 'intro' => '']);

    expect($changed)->toEqual(new SeoRule('projects', 'fr_FR', 'category=3', 2, 'New', 'D', 'H', '', [['question' => 'Q', 'answer' => 'A']], 4, 'then'))
        ->and($rule->withFields(['faq' => []])->faq)->toBe([])
        ->and($rule->withFields(['description' => ' d ', 'h1' => ' h '])->fields())->toMatchArray(['title' => 'T', 'description' => 'd', 'h1' => 'h']);
});
