<?php

declare(strict_types=1);

use Pollora\MeiliScout\Listings\Diagnostics\RouteProbe;

if (! function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = [])
    {
        return $GLOBALS['probe_response'];
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}

if (! function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response)
    {
        return $response['response']['code'];
    }
}

if (! function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response)
    {
        return $response['body'];
    }
}

if (! function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, $header)
    {
        return $response['headers'][$header] ?? '';
    }
}

test('a Location header sent twice is reported with both addresses', function () {
    $GLOBALS['probe_response'] = [
        'response' => ['code' => 301],
        'body' => '',
        'headers' => ['location' => ['https://example.test/a/', 'https://example.test/b/']],
    ];

    $probe = (new ReflectionMethod(RouteProbe::class, 'probe'))->invoke(null, 'Reordered', 'https://example.test/', 301);

    expect($probe['location'])->toBe('https://example.test/a/, https://example.test/b/');
});
