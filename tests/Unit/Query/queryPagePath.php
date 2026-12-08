<?php

declare(strict_types=1);

// WordPress finds a page by its path: not among the suite's stand-ins.

if (! defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}

if (! function_exists('get_page_by_path')) {
    function get_page_by_path(...$args)
    {
        return wpAnswer('get_page_by_path', $args);
    }
}
