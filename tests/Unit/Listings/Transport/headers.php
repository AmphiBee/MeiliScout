<?php

declare(strict_types=1);

// header() cannot be observed from the command line: the transport's calls are recorded instead

namespace Pollora\MeiliScout\Listings\Transport;

if (! function_exists('Pollora\MeiliScout\Listings\Transport\header')) {
    function header(string $header): void
    {
        $GLOBALS['wp_calls']['transport_header'][] = [$header];
    }
}
