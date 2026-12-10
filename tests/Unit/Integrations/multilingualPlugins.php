<?php

declare(strict_types=1);

// What the integrations ask PHP to know whether a plugin runs, answered in
// their namespace only: a global ICL_SITEPRESS_VERSION or pll_current_language()
// would change the whole suite, and could not be taken back.

namespace Pollora\MeiliScout\Integrations {

    if (! function_exists(__NAMESPACE__.'\defined')) {
        function defined(string $constant): bool
        {
            return \in_array($constant, $GLOBALS['seo_area_running'] ?? [], true) || \defined($constant);
        }

        function function_exists(string $function): bool
        {
            return \in_array($function, $GLOBALS['seo_area_running'] ?? [], true) || \function_exists($function);
        }
    }
}

namespace Pollora\MeiliScout\Tests\SeoArea {

    function pluginRuns(string ...$signs): void
    {
        $GLOBALS['seo_area_running'] = $signs;
    }
}
