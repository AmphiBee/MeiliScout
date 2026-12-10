<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Indexables\Post\QueryBuilder;

// 'any' is every type get_post_types() lists, or left open when there is no WordPress to ask
function anyTypeFilter(): string
{
    return function_exists('get_post_types')
        ? "post_type IN ['".implode("', '", get_post_types(['exclude_from_search' => false]))."'] AND "
        : '';
}
