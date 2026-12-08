<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Listings\Seo;

use Pollora\MeiliScout\Listings\Definition\DefinitionRegistry;
use Pollora\MeiliScout\Listings\Language\Languages;
use Pollora\MeiliScout\Listings\Seo\RuleKey;
use Pollora\MeiliScout\Listings\Seo\RulesCsv;
use Pollora\MeiliScout\Listings\Seo\SeoRule;
use Pollora\MeiliScout\Listings\Seo\SeoRulesService;
use Pollora\MeiliScout\Listings\State\ListingState;

use function Pollora\MeiliScout\Tests\SeoArea\isolate;
use function Pollora\MeiliScout\Tests\SeoArea\listing;
use function Pollora\MeiliScout\Tests\SeoArea\restore;

use Pollora\MeiliScout\Tests\SeoArea\RulesTable;

use function Pollora\MeiliScout\Tests\SeoArea\rulesTable;
use function Pollora\MeiliScout\Tests\SeoArea\term;

use Pollora\MeiliScout\Tests\SeoArea\TwoLanguages;

require_once __DIR__.'/support.php';

beforeEach(function () {
    isolate();
    $this->table = rulesTable();
    $this->definition = listing('projects', ['facets' => [
        'category' => ['source' => 'taxonomy:category'],
        'tag' => ['source' => 'taxonomy:post_tag'],
    ]]);
    $GLOBALS['terms'] = [3 => term(3, 'news', 'News'), 12 => term(12, 'php', 'PHP', 'post_tag')];
    $GLOBALS['tax_terms'] = array_values($GLOBALS['terms']);
});
afterEach(fn () => restore());

it('saves a rule with its key in canonical form, and says it is a new one', function () {
    $replaces = SeoRulesService::save(['listing' => 'projects', 'locale' => ' fr_FR ', 'key' => 'tag=php|category=news', 'title' => 'T']);

    expect($replaces)->toBeFalse()
        ->and($this->table->rows[1])->toMatchArray(['listing' => 'projects', 'locale' => 'fr_FR', 'rule_key' => 'category=3|tag=12', 'specificity' => 3]);
});

it('says a rule replaces the one of the same listing, language and key', function (array $input, bool $replaces) {
    $this->table->add(1, 'projects', 'fr_FR', 'category=3', ['title' => 'Old']);

    expect(SeoRulesService::save($input + ['listing' => 'projects', 'title' => 'New'], true))->toBe($replaces);
})->with([
    'the same' => [['locale' => 'fr_FR', 'key' => 'category=3'], true],
    'another language' => [['locale' => 'en_GB', 'key' => 'category=3'], false],
    'another key' => [['locale' => 'fr_FR', 'key' => 'category=*'], false],
    'an id' => [['id' => '1', 'key' => 'category=*'], true],
    'an id of zero' => [['id' => '0', 'key' => 'category=*'], false],
]);

it('writes nothing on a dry run', function () {
    SeoRulesService::save(['listing' => 'projects', 'title' => 'T'], true);

    expect($this->table->rows)->toBe([]);
});

it('updates the rule an id names', function () {
    $this->table->add(5, 'projects', '', '', ['title' => 'Old']);

    SeoRulesService::save(['id' => 5, 'listing' => 'projects', 'key' => 'category=3', 'title' => 'New']);

    expect($this->table->rows)->toHaveCount(1)
        ->and($this->table->rows[5]['rule_key'])->toBe('category=3');
});

it('refuses a rule it cannot save', function (array $input, string $message) {
    expect(fn () => SeoRulesService::save($input + ['listing' => 'projects', 'title' => 'T']))->toThrow(\InvalidArgumentException::class, $message)
        ->and($this->table->rows)->toBe([]);
})->with([
    'an unknown listing' => [['listing' => 'nowhere'], 'No valid listing "nowhere".'],
    'a locale that is not one' => [['locale' => 'French'], '"French" is not a locale'],
    'a locale with a tail' => [['locale' => 'fr_FR<'], 'is not a locale'],
    'no field at all' => [['title' => '  '], 'A rule needs at least one field'],
]);

it('accepts a rule with any single field', function (array $field) {
    SeoRulesService::save(['listing' => 'projects'] + $field);

    expect($this->table->rows)->toHaveCount(1);
})->with([
    'description' => [['description' => 'D']],
    'heading' => [['h1' => 'H']],
    'introduction' => [['intro' => 'I']],
    'questions' => [['faq' => [['question' => 'Q', 'answer' => 'A']]]],
]);

it('refuses a listing declared with errors', function () {
    DefinitionRegistry::declare('broken', ['post_types' => []]);

    expect(fn () => SeoRulesService::definition('broken'))->toThrow(\InvalidArgumentException::class, 'No valid listing "broken".');
});

it('copies a rule to the other languages, its terms translated, its text as it is', function () {
    $this->table->add(1, 'projects', 'fr_FR', 'category=3|tag=*', ['title' => 'Actus', 'faq' => [['question' => 'Q', 'answer' => 'A']]]);
    $languages = new TwoLanguages;
    $languages->terms[3]['en'] = term(33, 'news-en', 'News');
    Languages::use($languages);

    $report = SeoRulesService::duplicate(1);

    expect($report)->toBe(['created' => ['en_GB'], 'skipped' => []])
        ->and($this->table->rows[2])->toMatchArray(['locale' => 'en_GB', 'rule_key' => 'category=33|tag=*', 'specificity' => 2])
        ->and(json_decode($this->table->rows[2]['fields'], true))->toMatchArray(['title' => 'Actus', 'faq' => [['question' => 'Q', 'answer' => 'A']]]);
});

it('skips a language where a term has no translation', function () {
    $this->table->add(1, 'projects', 'fr_FR', 'category=3', ['title' => 'Actus']);
    Languages::use(new TwoLanguages);

    expect(SeoRulesService::duplicate(1))->toBe(['created' => [], 'skipped' => ['en_GB' => 'The term 3 has no translation.']])
        ->and($this->table->rows)->toHaveCount(1);
});

it('skips a language whose rule exists already', function () {
    $this->table->add(1, 'projects', 'fr_FR', 'category=*', ['title' => 'Actus']);
    $this->table->add(2, 'projects', 'en_GB', 'category=*', ['title' => 'News']);
    Languages::use(new TwoLanguages);

    expect(SeoRulesService::duplicate(1))->toBe(['created' => [], 'skipped' => ['en_GB' => 'A rule exists already.']])
        ->and($this->table->rows[2]['fields'])->toContain('News');
});

it('copies neither a rule that does not exist nor one for every language', function (int $id, string $message) {
    $this->table->add(1, 'projects', '', '', ['title' => 'All']);
    Languages::use(new TwoLanguages);

    expect(fn () => SeoRulesService::duplicate($id))->toThrow(\InvalidArgumentException::class, $message)
        ->and($this->table->rows)->toHaveCount(1);
})->with([
    'unknown' => [9, 'No such rule.'],
    'every language' => [1, 'This rule is for every language already.'],
]);

it('previews what a URL of a listing tells search engines', function () {
    listing('routed', ['route' => ['page' => 5]]);
    wpStub('get_permalink', 'https://example.test/projects/');
    wpStub('get_the_title', 'Projects &amp; co');
    wpStub('get_bloginfo', 'Example');
    wpStub('get_locale', 'fr_FR');
    $this->table->add(1, 'routed', 'fr_FR', '', ['title' => '{title} | {site}']);

    $preview = SeoRulesService::preview('https://example.test/projects/?sort=date');

    expect($preview)->toMatchArray([
        'listing' => 'routed',
        'url' => 'https://example.test/projects/',
        'indexable' => false,
        'reason' => 'empty',
        'state_url' => 'https://example.test/projects/',
        'not_found' => false,
        'seo' => true,
        'locale' => 'fr_FR',
        'adapter' => 'WordPress',
        'structured_data' => [],
    ])
        ->and($preview['canonical_url'])->toBe('https://example.test/projects/');
});

it('previews the rule that names a view, and a page past the last', function () {
    listing('routed', ['route' => ['page' => 5]]);
    wpStub('get_permalink', 'https://example.test/projects/');
    wpStub('get_the_title', 'Projects');
    wpStub('get_bloginfo', 'Example');
    wpStub('get_locale', 'fr_FR');
    wpStub('get_query_var', '');
    $GLOBALS['wp_options']['meiliscout_seo_rules_version'] = 1;
    $this->table = $GLOBALS['wpdb'] = new class extends RulesTable
    {
        public function get_row(string $sql, string $output): ?array
        {
            return $this->rows[1] ?? null;
        }
    };
    $this->table->add(1, 'routed', 'fr_FR', '', ['title' => '{title} | {site}']);

    $preview = SeoRulesService::preview('https://example.test/projects/page/3/');

    expect($preview)->toMatchArray(['rule' => 1, 'rule_key' => '', 'rule_label' => 'Without filters', 'title' => 'Projects | Example - Page 3', 'not_found' => true]);
});

it('previews no URL a listing is not routed at, listings with errors passed over', function () {
    DefinitionRegistry::declare('broken', ['post_types' => []]);
    listing('routed', ['route' => ['page' => 5]]);
    wpStub('get_permalink', 'https://example.test/projects/');

    expect(fn () => SeoRulesService::preview('https://example.test/elsewhere/'))->toThrow(\InvalidArgumentException::class, 'No listing has this URL');
});

it('exports the rules, their key read back for people, questions as JSON', function () {
    $csv = RulesCsv::export([
        new SeoRule('projects', 'fr_FR', 'category=3', title: 'A "quoted", title', faq: [['question' => 'Où ?', 'answer' => 'a/b']]),
        new SeoRule('gone', '', 'category=3', description: 'D'),
    ]);

    $rows = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim($csv)));

    expect($rows[0])->toBe(RulesCsv::COLUMNS)
        ->and($rows[1])->toBe(['projects', 'fr_FR', 'category=3', 'A "quoted", title', '', '', '', '[{"question":"Où ?","answer":"a/b"}]', RuleKey::label($this->definition, 'category=3')])
        ->and($rows[1][8])->toEndWith(': News')
        ->and($rows[2])->toBe(['gone', '', 'category=3', '', 'D', '', '', '', '']);
});

it('imports rows by their columns\' names, in any order, after a byte order mark', function () {
    $this->table->add(1, 'projects', '', '', ['title' => 'Old']);
    $csv = "\xEF\xBB\xBF Title , LISTING ,key\nNew,projects,\n\n ,, \nOther,projects,category=news\n";

    $report = RulesCsv::import($csv);

    expect($report)->toBe(['created' => 1, 'updated' => 1, 'errors' => []])
        ->and($this->table->rows[1]['fields'])->toContain('"title":"New"')
        ->and($this->table->rows[2]['rule_key'])->toBe('category=3');
});

it('imports the good rows and reports the line of each bad one', function () {
    $report = RulesCsv::import("listing,title\nnowhere,T\nprojects,T\nprojects\n");

    expect($report['created'])->toBe(1)
        ->and($report['errors'])->toBe([
            ['line' => 2, 'message' => 'No valid listing "nowhere".'],
            ['line' => 4, 'message' => 'A rule needs at least one field: title, description, heading, introduction or questions.'],
        ]);
});

it('imports nothing from a file without a listing column', function (string $csv) {
    expect(RulesCsv::import($csv))->toBe(['created' => 0, 'updated' => 0, 'errors' => [['line' => 1, 'message' => 'The first line must name the columns, listing at least.']]]);
})->with([
    'no header' => ['projects,Title'],
    'empty' => [''],
]);

it('counts what an import would do on a dry run, and writes nothing', function () {
    $report = RulesCsv::import("listing,title\nprojects,T\n", true);

    expect($report['created'])->toBe(1)
        ->and($this->table->rows)->toBe([]);
});

it('finds a term by id or slug when a key is normalized', function (string $key, string $expected) {
    wpStub('get_term_by', fn (string $field, string $value) => $value === 'news' ? term(3, 'news', 'News') : false);

    expect(RuleKey::normalize($this->definition, $key))->toBe($expected);
})->with([
    'an id' => ['category=3', 'category=3'],
    'a slug' => ['category=news', 'category=3'],
]);

it('refuses a term id that is no term', function () {
    expect(fn () => RuleKey::normalize($this->definition, 'category=99'))->toThrow(\InvalidArgumentException::class, 'No term "99" in the taxonomy category.');
});

it('describes a state of one term per facet', function () {
    $selection = RuleKey::selection($this->definition, new ListingState(['tag' => ['php'], 'category' => ['news']]));

    expect(array_map(fn ($term) => $term->term_id, $selection))->toBe(['category' => 3, 'tag' => 12]);
});

it('describes no other state', function (ListingState $state) {
    expect(RuleKey::selection($this->definition, $state))->toBeNull();
})->with([
    'a search' => [new ListingState(search: 'x')],
    'a range' => [new ListingState(ranges: ['price' => ['min' => 1.0]])],
    'two terms of a facet' => [new ListingState(['category' => ['news', 'events']])],
    'no such term' => [new ListingState(['category' => ['nope']])],
]);

it('describes no state of three facets, nor of a facet that is no taxonomy list', function () {
    $definition = listing('wide', ['facets' => [
        'category' => ['source' => 'taxonomy:category'],
        'tag' => ['source' => 'taxonomy:post_tag'],
        'other' => ['source' => 'taxonomy:post_tag', 'param' => 'o'],
        'color' => ['source' => 'meta:color'],
    ]]);

    expect(RuleKey::selection($definition, new ListingState(['category' => ['news'], 'tag' => ['php'], 'other' => ['php']])))->toBeNull()
        ->and(RuleKey::selection($definition, new ListingState(['color' => ['red']])))->toBeNull();
});

it('labels a key with the names of the site\'s terms', function () {
    expect(RuleKey::label($this->definition, 'tag=12|category=88'))->toBe('Tag: PHP, Category: #88');
});
