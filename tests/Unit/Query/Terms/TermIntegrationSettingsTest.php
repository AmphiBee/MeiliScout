<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms;

use Pollora\MeiliScout\Query\Terms\TermAutoIntegration;
use Pollora\MeiliScout\Query\Terms\TermQueryAdapter;
use Pollora\MeiliScout\Query\Terms\TermQueryPlan;
use Pollora\MeiliScout\Query\Terms\TermSqlFilters;

require_once __DIR__.'/termFixtures.php';

beforeEach(function () {
    $this->globals = [$GLOBALS['wp_filter'] ?? null, $GLOBALS['pagenow'] ?? null, $_REQUEST['action'] ?? null];
    $GLOBALS['wp_options'] = [];
    unset($GLOBALS['is_admin'], $GLOBALS['doing_ajax']);
    TermSqlFilters::reset();
});
afterEach(function () {
    [$GLOBALS['wp_filter'], $GLOBALS['pagenow'], $action] = $this->globals;
    $_REQUEST['action'] = $action;
    if ($action === null) {
        unset($_REQUEST['action']);
    }
    $GLOBALS['wp_options'] = [];
});

it('has everything off until it is saved', function (mixed $saved) {
    $GLOBALS['wp_options']['meiliscout/term_query_integration'] = $saved;

    expect(TermAutoIntegration::settings())->toBe(['search' => false, 'rest_search' => false, 'admin' => false]);
})->with([null, 'on', [[]]]);

it('saves only the known settings, as booleans', function () {
    TermAutoIntegration::save(['search' => '1', 'admin' => 0, 'other' => true]);

    expect($GLOBALS['wp_options']['meiliscout/term_query_integration'])->toBe(['search' => true, 'rest_search' => false, 'admin' => false])
        ->and(TermAutoIntegration::settings()['search'])->toBeTrue();
});

it('lets the query decide for itself', function (mixed $asked, bool $wanted) {
    $GLOBALS['filters']['meiliscout/integrate_term_query'] = ! $wanted;

    expect(TermAutoIntegration::wants(ParsedTermQuery::with(['use_meilisearch' => $asked])))->toBe($wanted);
})->with([[true, true], [false, false]]);

it('lets the site skip or force a query that did not ask', function (array $filters, bool $wanted) {
    $GLOBALS['filters'] = $filters;

    expect(TermAutoIntegration::wants(ParsedTermQuery::with()))->toBe($wanted);
})->with([
    'by default' => [[], false],
    'forced' => [['meiliscout/integrate_term_query' => true], true],
    'skipped' => [['meiliscout/skip_term_query_integration' => true, 'meiliscout/integrate_term_query' => true], false],
]);

it('covers the tag box search and the admin term list when set to', function (array $settings, bool $ajax, ?string $action, bool $admin, string $page, bool $covered) {
    TermAutoIntegration::save($settings);
    wpStub('wp_doing_ajax', $ajax);
    wpStub('is_admin', $admin);
    $GLOBALS['pagenow'] = $page;
    $_REQUEST['action'] = $action;

    expect(TermAutoIntegration::covers(ParsedTermQuery::with()))->toBe($covered);
})->with([
    'tag box' => [['search' => true], true, 'ajax-tag-search', true, 'admin-ajax.php', true],
    'tag box, off' => [['admin' => true], true, 'ajax-tag-search', true, 'edit-tags.php', false],
    'another ajax action' => [['search' => true], true, 'heartbeat', true, 'admin-ajax.php', false],
    'term list' => [['admin' => true], false, null, true, 'edit-tags.php', true],
    'term list, off' => [['search' => true], false, null, true, 'edit-tags.php', false],
    'another admin page' => [['admin' => true], false, null, true, 'edit.php', false],
    'the front' => [['admin' => true], false, null, false, 'edit-tags.php', false],
]);

it('asks for Meilisearch on a REST term search when set to', function (array $settings, array $args, array $expected) {
    TermAutoIntegration::save($settings);

    expect(TermAutoIntegration::restQuery($args))->toBe($expected);
})->with([
    'a search' => [['rest_search' => true], ['search' => 'a'], ['search' => 'a', 'use_meilisearch' => true]],
    'no search' => [['rest_search' => true], ['search' => ''], ['search' => '']],
    'already decided' => [['rest_search' => true], ['search' => 'a', 'use_meilisearch' => false], ['search' => 'a', 'use_meilisearch' => false]],
    'off' => [[], ['search' => 'a'], ['search' => 'a']],
]);

it('reads the parsed meta query, never the shortcuts', function () {
    $query = ParsedTermQuery::with(['meta_key' => 'k', 'meta_value' => 'v', 'hide_empty' => true], [['key' => 'color']]);
    $adapter = new TermQueryAdapter($query);

    expect($adapter->get('meta_query'))->toBe([['key' => 'color']])
        ->and($adapter->get('meta_key', 'none'))->toBe('none')
        ->and($adapter->get('meta_value'))->toBeNull()
        ->and($adapter->get('hide_empty'))->toBeTrue()
        ->and($adapter->get('missing', 3))->toBe(3)
        ->and($adapter->set('number', 4))->toBe(4)
        ->and($query->query_vars['number'])->toBe(4)
        ->and($adapter->termQuery())->toBe($query)
        ->and((new TermQueryAdapter(ParsedTermQuery::with()))->get('meta_query'))->toBe([]);
});

it('joins the filters, grouping those that are alternatives', function () {
    $plan = new TermQueryPlan;
    expect($plan->params())->toBe([]);

    $plan->filters = ['count > 0', 'a = 1 OR b = 2'];
    $plan->sort = ['name_sort:asc'];

    expect($plan->params())->toBe(['filter' => 'count > 0 AND (a = 1 OR b = 2)', 'sort' => ['name_sort:asc']]);
});

it('lets Meilisearch page only what WordPress limits and orders in SQL', function (bool $limited, ?array $listOrder, bool $paged) {
    $plan = new TermQueryPlan;
    $plan->limited = $limited;
    $plan->listOrder = $listOrder;

    expect($plan->pagedByMeilisearch())->toBe($paged);
})->with([
    [true, null, true],
    [false, null, false],
    [true, ['field' => 'term_id', 'values' => [1], 'desc' => false], false],
]);

it('watches each SQL filter first and last, once', function () {
    $watching = new \ReflectionProperty(TermSqlFilters::class, 'watching');
    $before = $watching->getValue();
    $watching->setValue(null, false);
    $actions = $GLOBALS['actions'] ?? [];
    $GLOBALS['actions'] = [];

    try {
        TermSqlFilters::watch();
        TermSqlFilters::watch();

        expect($GLOBALS['actions']['pre_get_terms'])->toBe([['callback' => [TermSqlFilters::class, 'open'], 'priority' => PHP_INT_MIN]])
            ->and(wpCalls('add_filter'))->toHaveCount(8)
            ->toContain(['terms_clauses', [TermSqlFilters::class, 'given'], PHP_INT_MIN])
            ->toContain(['terms_clauses', [TermSqlFilters::class, 'returned'], PHP_INT_MAX]);
    } finally {
        $watching->setValue(null, $before);
        $GLOBALS['actions'] = $actions;
    }
});

it('names the changed filter only when a callback on it is not declared harmless', function (array $ignored, ?string $hook) {
    $GLOBALS['wp_filter'] = ['terms_clauses' => (object) ['callbacks' => [
        PHP_INT_MIN => [['function' => [TermSqlFilters::class, 'given']]],
        10 => [['function' => 'my_filter'], ['function' => [\ArrayObject::class, 'count']]],
        PHP_INT_MAX => [['function' => [TermSqlFilters::class, 'returned']]],
    ]]];
    $GLOBALS['filters']['meiliscout/ignored_term_sql_filters'] = $ignored;

    expect(TermSqlFilters::changedBy(['terms_clauses']))->toBe($hook);
})->with([
    'nothing declared' => [[], 'terms_clauses'],
    'one of two declared' => [['my_filter'], 'terms_clauses'],
    'both declared' => [['my_filter', 'ArrayObject::count'], null],
    'by the callable itself' => [['my_filter', [\ArrayObject::class, 'count']], null],
    'the whole hook' => [['terms_clauses'], null],
]);

it('closes no frame for a query that never fired pre_get_terms', function () {
    TermSqlFilters::open('not a query');

    expect(TermSqlFilters::close(ParsedTermQuery::with()))->toBe([]);
});
