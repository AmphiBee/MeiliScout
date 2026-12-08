<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Diagnostics;

if (! defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

/**
 * A $wpdb answering by what the SQL asks: the first pattern found in it wins.
 *
 * @param  array<string, mixed>  $answers  Part of the SQL, once prepared => what it returns
 */
function siteDatabase(array $answers = []): object
{
    return new class($answers)
    {
        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public string $terms = 'wp_terms';

        public string $termmeta = 'wp_termmeta';

        public string $term_taxonomy = 'wp_term_taxonomy';

        public string $term_relationships = 'wp_term_relationships';

        public function __construct(private array $answers) {}

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function get_var(string $sql): mixed
        {
            return $this->answer($sql, null);
        }

        public function get_row(string $sql, string $output = 'OBJECT'): mixed
        {
            return $this->answer($sql, null);
        }

        public function get_col(string $sql): array
        {
            return $this->answer($sql, []);
        }

        public function get_results(string $sql): array
        {
            return $this->answer($sql, []);
        }

        private function answer(string $sql, mixed $default): mixed
        {
            $sql = (string) preg_replace('/\s+/', ' ', $sql);

            foreach ($this->answers as $part => $answer) {
                if (str_contains($sql, $part)) {
                    return $answer;
                }
            }

            return $default;
        }
    };
}
