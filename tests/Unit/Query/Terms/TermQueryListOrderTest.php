<?php

declare(strict_types=1);

namespace {
    if (! function_exists('sanitize_title_for_query')) {
        function sanitize_title_for_query($title)
        {
            return strtolower((string) $title);
        }
    }
    if (! function_exists('wp_parse_id_list')) {
        function wp_parse_id_list($list)
        {
            return array_unique(array_map(fn ($id) => abs((int) $id), (array) $list));
        }
    }
    if (! class_exists('WP_Term_Query', false)) {
        class WP_Term_Query
        {
            public array $query_vars = [];
        }
    }
}

namespace Pollora\MeiliScout\Tests\Unit\Query\Terms {

    use Pollora\MeiliScout\Query\Terms\TermQueryBuilder;
    use Pollora\MeiliScout\Query\Terms\TermQueryPlan;
    use ReflectionMethod;

    // The order of a list is read from its positions: keys of the caller's array used to be taken for them
    test('the order of a list ignores the keys of the array given', function (string $orderby, string $var, array $given, array $expected) {
        $query = new \WP_Term_Query;
        $query->query_vars = ['orderby' => $orderby, $var => $given];
        $plan = new TermQueryPlan;

        (new ReflectionMethod(TermQueryBuilder::class, 'order'))->invoke(new TermQueryBuilder, $query, $plan);

        expect($plan->listOrder['values'])->toBe($expected);
    })->with([
        'include' => ['include', 'include', ['x' => 9, 'y' => 4], [9, 4]],
        'slug__in' => ['slug__in', 'slug', ['x' => 'B', 'y' => 'A'], ['b', 'a']],
    ]);
}
