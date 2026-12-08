<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Query\SqlFilterWatch;

use Pollora\MeiliScout\Query\QuerySupport;
use Pollora\MeiliScout\Query\SqlFilters;
use Pollora\MeiliScout\Query\WPQueryAdapter;

/** @return list<\ReflectionProperty> */
function watchedState(): array
{
    return [new \ReflectionProperty(SqlFilters::class, 'given'), new \ReflectionProperty(SqlFilters::class, 'changed')];
}

beforeEach(function () {
    unset($GLOBALS['logged_in'], $GLOBALS['post_counts'], $GLOBALS['posts'], $GLOBALS['capabilities'], $GLOBALS['is_admin'], $GLOBALS['doing_ajax']);
    $this->state = array_map(fn ($property) => $property->getValue(), watchedState());
    $this->globals = [$GLOBALS['wp_filter'] ?? null, $GLOBALS['actions'] ?? [], $GLOBALS['wp_options'] ?? []];
    $GLOBALS['actions'] = [];
    $GLOBALS['wp_options'] = [];
    $GLOBALS['wp_filter'] = ['posts_where' => (object) ['callbacks' => [
        PHP_INT_MIN => [['function' => [SqlFilters::class, 'given']]],
        10 => [['function' => 'members_only']],
        PHP_INT_MAX => [['function' => [SqlFilters::class, 'returned']]],
    ]]];
    SqlFilters::watch();
});

afterEach(function () {
    foreach (watchedState() as $index => $property) {
        $property->setValue(null, $this->state[$index]);
    }
    [$GLOBALS['wp_filter'], $GLOBALS['actions'], $GLOBALS['wp_options']] = $this->globals;
});

/** Runs a filter of WP_Query through the watchers, a plugin's change in between. */
function runSqlFilter(\WP_Query $query, string $hook, string $given, string $returned): string
{
    wpStub('current_filter', $hook);
    SqlFilters::given($given, $query);

    return SqlFilters::returned($returned, $query);
}

it('watches every SQL filter of WP_Query, first and last', function () {
    $calls = wpCalls('add_filter');

    expect($calls)->toHaveCount(2 * count(SqlFilters::HOOKS))
        ->toContain(['posts_clauses', [SqlFilters::class, 'given'], PHP_INT_MIN, 2])
        ->toContain(['posts_clauses', [SqlFilters::class, 'returned'], PHP_INT_MAX, 2])
        ->and($GLOBALS['actions']['pre_get_posts'])->toBe([['callback' => [SqlFilters::class, 'forget'], 'priority' => PHP_INT_MIN]]);
});

it('names the filter a plugin changed the SQL with, and sends the query to MySQL', function () {
    $query = new \WP_Query;

    expect(runSqlFilter($query, 'posts_where', 'a', 'a AND b'))->toBe('a AND b')
        ->and(SqlFilters::changedBy($query))->toBe('posts_where')
        ->and(QuerySupport::check(new WPQueryAdapter($query)))->toBe('sql_filter:posts_where');
});

it('keeps a query whose SQL is left as it was', function () {
    $query = new \WP_Query;
    runSqlFilter($query, 'posts_where', 'a', 'a');

    expect(SqlFilters::changedBy($query))->toBeNull();
});

it('compares the filters of each query apart', function () {
    $changed = new \WP_Query;
    $other = new \WP_Query;
    runSqlFilter($changed, 'posts_where', 'a', 'b');

    expect(SqlFilters::changedBy($other))->toBeNull();
});

it('ignores a change when what made it is declared harmless', function (array $ignored, ?string $hook) {
    $query = new \WP_Query;
    runSqlFilter($query, 'posts_where', 'a', 'b');
    $GLOBALS['filters']['meiliscout/ignored_sql_filters'] = $ignored;

    expect(SqlFilters::changedBy($query))->toBe($hook);
})->with([
    'the hook' => [['posts_where'], null],
    'the callback' => [['members_only'], null],
    'another callback' => [['something_else'], 'posts_where'],
]);

it('forgets the previous run of a query', function () {
    $query = new \WP_Query;
    runSqlFilter($query, 'posts_where', 'a', 'b');
    SqlFilters::forget($query);

    expect(SqlFilters::changedBy($query))->toBeNull();
});

it('records nothing outside a filter', function () {
    $query = new \WP_Query;
    wpStub('current_filter', false);

    expect(SqlFilters::returned('b', $query))->toBe('b')
        ->and(SqlFilters::given('a'))->toBe('a')
        ->and(SqlFilters::returned('b'))->toBe('b')
        ->and(SqlFilters::changedBy($query))->toBeNull();
});

it('names a callback whatever its kind', function (mixed $callback, string $name) {
    expect(SqlFilters::name($callback))->toBe($name);
})->with([
    'a function' => ['my_function', 'my_function'],
    'a closure' => [fn () => fn () => null, 'Closure'],
    'a static method' => [[\ArrayObject::class, 'count'], 'ArrayObject::count'],
    'a method of an object' => [[new \ArrayObject, 'count'], 'ArrayObject::count'],
    'nothing callable' => [42, 'unknown'],
]);

it('names an invokable object after its class', function () {
    expect(SqlFilters::name(new \ArrayIterator))->toBe('ArrayIterator::__invoke');
});
