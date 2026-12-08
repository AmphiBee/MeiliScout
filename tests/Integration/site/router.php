<?php

/**
 * The router of PHP's built-in server: existing files as they are, every other
 * URL to WordPress, as nginx or Apache do. Without it the server sets
 * PATH_INFO on those URLs, which WordPress then resolves instead of
 * REQUEST_URI.
 */

declare(strict_types=1);

$root = (string) $_SERVER['DOCUMENT_ROOT'];
$path = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));

if (is_file($root.$path) || is_file(rtrim($root.$path, '/').'/index.php')) {
    return false;
}

unset($_SERVER['PATH_INFO']);
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root.'/index.php';
chdir($root);

require $root.'/index.php';
