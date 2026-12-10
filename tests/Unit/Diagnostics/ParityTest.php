<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Diagnostics;

use Pollora\MeiliScout\Diagnostics\QueryParity;
use Pollora\MeiliScout\Diagnostics\TermQueryParity;
use Pollora\MeiliScout\Query\QuerySupport;
use Pollora\MeiliScout\Services\SearchFallbacks;

require_once __DIR__.'/fakeSite.php';

beforeEach(function () {
    $this->wpdb = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wp_options'] = [];
    $GLOBALS['wpdb'] = siteDatabase();
    wpStub('get_users', []);
    wpStub('get_terms', []);
    SearchFallbacks::reset();
});
afterEach(function () {
    $GLOBALS['wpdb'] = $this->wpdb;
    $GLOBALS['wp_options'] = [];
});

/** @return array<string, array{label: string, args: array<string, mixed>|null, mode: string, keys: list<string>}> */
function casesByLabel(string $parity): array
{
    return array_column($parity::cases(), null, 'label');
}

function parityMethod(string $class, string $method): \ReflectionMethod
{
    return new \ReflectionMethod($class, $method);
}

it('counts the outcomes, in order', function () {
    $results = [['outcome' => 'OK'], ['outcome' => 'DIFF'], ['outcome' => 'OK']];

    expect(QueryParity::tally($results))->toBe(['DIFF' => 1, 'OK' => 2])
        ->and(QueryParity::tally([]))->toBe([]);
});

it('names every case once', function (string $parity) {
    $labels = array_column($parity::cases(), 'label');

    expect($labels)->toBe(array_values(array_unique($labels)));
})->with([QueryParity::class, TermQueryParity::class]);

it('has a fallback case for every argument nothing translates', function () {
    $cases = casesByLabel(QueryParity::class);

    foreach (QuerySupport::UNTRANSLATED as $var => $args) {
        expect($cases["untranslated {$var}"])->toMatchArray(['args' => $args, 'mode' => QueryParity::MODE_FALLBACK]);
    }
});

it('leaves out the arguments of the cases the site has no data for', function (string $parity, array $without, array $with) {
    $cases = casesByLabel($parity);

    foreach ($without as $label) {
        expect($cases[$label]['args'])->toBeNull();
    }

    foreach ($with as $label) {
        expect($cases[$label]['args'])->toBeArray();
    }
})->with([
    'posts' => [QueryParity::class, ['cat', 'author', 'p', 'year', 'meta_query IN', 'post_mime_type image', 'custom taxonomy query var'], ['post_type page', 'orderby date ASC']],
    'terms' => [TermQueryParity::class, ['include', 'child_of', 'slug', 'custom taxonomy', 'meta_query numeric', 'object_ids', 'search'], ['post_tag, defaults', 'fields ids']],
]);

it('fills the post cases with the data of the site', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_meta_keys'] = ['price'];
    wpStub('get_terms', fn (array $args) => array_map(fn (int $i) => (object) ['term_id' => 20 + $i, 'slug' => "{$args['taxonomy']}-{$i}", 'name' => "N{$i}", 'term_taxonomy_id' => 30 + $i], [0, 1]));
    $GLOBALS['wpdb'] = siteDatabase([
        "post_type = 'post' AND post_status = 'publish' ORDER BY ID" => range(1, 12),
        'ORDER BY COUNT(*) DESC LIMIT 1' => 'product',
        "pm.meta_value <> ''" => ['1', '2', '3', '4', '5'],
    ]);

    $cases = casesByLabel(QueryParity::class);

    expect($cases['p']['args'])->toBe(['p' => 6])
        ->and($cases['post__in']['args'])->toBe(['post__in' => [4, 2, 9]])
        ->and($cases['cat negative']['args'])->toBe(['cat' => -20])
        ->and($cases['category_name a+b (AND)']['args'])->toBe(['category_name' => 'category-0+category-1'])
        ->and($cases['tag__in']['args'])->toBe(['tag__in' => [20, 21]])
        ->and($cases['meta_query BETWEEN NUMERIC']['args']['meta_query'][0])->toBe(['key' => 'price', 'value' => [2, 4], 'compare' => 'BETWEEN', 'type' => 'NUMERIC'])
        ->and($cases['orderby meta_value_num'])->toMatchArray(['mode' => QueryParity::MODE_SORTED, 'keys' => ['meta:price']]);
});

it('fills the term cases with the data of the site', function () {
    $GLOBALS['wp_options']['meiliscout/indexed_term_meta_keys'] = ['position', 'color', 'aliases'];
    $row = fn (int $i) => (object) ['slug' => "tag-{$i}", 'name' => "Étiquette {$i}", 'term_taxonomy_id' => 40 + $i];
    $GLOBALS['wpdb'] = siteDatabase([
        "taxonomy = 'post_tag' AND count > 0 ORDER BY term_id" => ['1', '2', '3', '4', '5', '6'],
        'LIMIT 4' => [$row(1), $row(2), $row(3), $row(4)],
        'top.count = 0' => ['top' => '7', 'middle' => '8', 'leaf' => '9'],
        'REGEXP' => 'Sécurité',
        'GROUP BY taxonomy' => 'genre',
        'NOT EXISTS (SELECT 1' => '15',
        'FROM wp_termmeta' => '3',
        "post_status = 'publish' ORDER BY ID LIMIT 1" => '50',
        'LIMIT 2, 4' => ['52', '53', '54'],
        "post_status = 'draft'" => '60',
    ]);

    $cases = casesByLabel(TermQueryParity::class);

    expect($cases['include']['args']['include'])->toBe([4, 1, 6])
        ->and($cases['slug list + orderby slug__in']['args']['slug'])->toBe(['tag-4', 'tag-3', 'tag-2', 'tag-1'])
        ->and($cases['name list']['args']['name'])->toBe(['Étiquette 1', 'Étiquette 2'])
        ->and($cases['term_taxonomy_id']['args']['term_taxonomy_id'])->toBe([42, 43])
        ->and($cases['hide_empty keeps an empty term with posts below']['args']['include'])->toBe([7, 8, 9, 15])
        ->and($cases['name, other case and accents']['args']['name'])->toBe('SÉCURITÉ')
        ->and($cases['custom taxonomy']['args']['taxonomy'])->toBe('genre')
        ->and($cases['search']['args']['search'])->toBe('tiqu')
        ->and($cases['meta_query numeric']['args'])->toBeArray()
        ->and($cases['object_ids']['args']['object_ids'])->toBe([50])
        ->and($cases['object_ids, fields ids']['args']['object_ids'])->toBe([52, 53, 54])
        ->and($cases['object_ids, a draft']['args']['object_ids'])->toBe([60]);
});

it('runs only the cases asked for, and skips those without data', function (string $parity, string $filter, string $label) {
    expect($parity::runCases($filter))->toBe([['case' => $label, 'outcome' => QueryParity::SKIP, 'notes' => ['the site lacks the data for this case']]]);
})->with([
    'posts, any case' => [QueryParity::class, 'AUTHOR NEGATIVE', 'author negative (exclude)'],
    'terms' => [TermQueryParity::class, 'exclude_tree', 'exclude_tree'],
]);

it('reports a query Meilisearch did not intercept as a fallback, and restores the user', function () {
    wpStub('get_current_user_id', 3);

    $result = QueryParity::compare(['_user' => 5, 'post_type' => 'page']);

    expect($result)->toMatchArray(['outcome' => QueryParity::FALLBACK, 'reason' => null, 'notes' => ['not intercepted'], 'mysql_found' => 0, 'meili_ids' => []])
        ->and(wpCalls('wp_set_current_user'))->toBe([[5], [5], [3]]);
});

it('reports an exception as an error, with the user restored', function (string $parity) {
    wpStub('get_current_user_id', 3);
    wpStub('wp_set_current_user', function (int $id): void {
        if ($id === 5) {
            throw new \RuntimeException('no such user');
        }
    });

    expect($parity::compare(['_user' => 5]))->toBe(['outcome' => QueryParity::ERROR, 'notes' => ['RuntimeException: no such user']])
        ->and(wpCalls('wp_set_current_user'))->toBe([[5], [3]]);
})->with([QueryParity::class, TermQueryParity::class]);

it('compares the fields of the same post on both engines', function () {
    $differences = parityMethod(QueryParity::class, 'fieldDifferences');
    $mysql = new \WP_Post(1, post_title: 'Bees', post_content: 'a');
    $meili = new \WP_Post(1, post_title: 'Wasps', post_content: 'a');

    expect($differences->invoke(null, $mysql, $meili))->toHaveCount(1)
        ->and($differences->invoke(null, $mysql, $meili)[0])->toContain('post_title', 'Bees', 'Wasps')
        ->and($differences->invoke(null, $mysql, new \WP_Post(2, post_title: 'Wasps')))->toBe([])
        ->and($differences->invoke(null, $mysql, null))->toBe([]);
});

it('compares the fields of the same term on both engines', function () {
    $differences = parityMethod(TermQueryParity::class, 'fieldDifferences');
    $term = function (int $id, string $name): \WP_Term {
        $term = new \WP_Term;
        $term->term_id = $id;
        $term->name = $name;

        return $term;
    };

    expect($differences->invoke(null, $term(1, 'Bees'), $term(1, 'Wasps')))->toBe(["WP_Term->name 'Bees' vs 'Wasps'"])
        ->and($differences->invoke(null, $term(1, 'Bees'), $term(2, 'Wasps')))->toBe([])
        ->and($differences->invoke(null, null, $term(1, 'Bees')))->toBe([]);
});

it('tells what the posts are', function () {
    $shape = parityMethod(QueryParity::class, 'shape');

    expect($shape->invoke(null, null))->toBe('none')
        ->and($shape->invoke(null, new \WP_Post(1)))->toBe('WP_Post')
        ->and($shape->invoke(null, new \stdClass))->toBe('stdClass')
        ->and($shape->invoke(null, 4))->toBe('integer');
});

it('gives posts that tie the same sort key', function () {
    wpStub('get_post', fn (int $id) => $id === 1 ? new \WP_Post(1, post_title: ' Été ', post_type: 'page') : null);
    wpStub('get_post_meta', '12');
    $sortKey = parityMethod(QueryParity::class, 'sortKey');

    expect($sortKey->invoke(null, 1, ['title', 'meta:price', 'post_type']))->toBe('été | 12 | page')
        ->and($sortKey->invoke(null, 2, ['post_type']))->toBe('')
        ->and(wpCalls('get_post_meta'))->toBe([[1, 'price', true]]);
});

it('gives terms that tie the same sort key', function () {
    wpStub('get_term', function (int $id): ?\WP_Term {
        if ($id !== 1) {
            return null;
        }

        $term = new \WP_Term;
        $term->term_id = 1;
        $term->name = ' Été ';
        $term->parent = 4;

        return $term;
    });
    wpStub('get_term_meta', 'blue');
    $sortKey = parityMethod(TermQueryParity::class, 'sortKey');

    expect($sortKey->invoke(null, 1, ['name', 'meta:color', 'parent']))->toBe('été | blue | 4')
        ->and($sortKey->invoke(null, 2, ['name']))->toBe('')
        ->and(wpCalls('get_term_meta'))->toBe([[1, 'color', true]]);
});
