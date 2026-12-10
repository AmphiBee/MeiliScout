<?php

declare(strict_types=1);

// The query parsers WP_Query and WP_Term_Query hold: the builders only read what they parsed.

if (! class_exists('WP_Meta_Query', false)) {
    class WP_Meta_Query
    {
        /** @param  array<int|string, mixed>  $queries */
        public function __construct(public array $queries = []) {}
    }
}

if (! class_exists('WP_Tax_Query', false)) {
    class WP_Tax_Query
    {
        /**
         * @param  array<int|string, mixed>  $queries
         * @param  array<string, mixed>  $queried_terms
         */
        public function __construct(public array $queries = [], public array $queried_terms = []) {}
    }
}
