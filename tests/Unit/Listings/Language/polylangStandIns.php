<?php

declare(strict_types=1);

// Polylang's functions, in the adapter's namespace only: function_exists()
// still says Polylang is absent, for the rest of the suite.

namespace Pollora\MeiliScout\Listings\Language {
    if (! function_exists(__NAMESPACE__.'\PLL')) {
        function PLL(...$args)
        {
            return \wpAnswer('PLL', $args);
        }

        function pll_current_language(...$args)
        {
            return \wpAnswer('pll_current_language', $args, false);
        }

        function pll_default_language(...$args)
        {
            return \wpAnswer('pll_default_language', $args, false);
        }

        function pll_languages_list(...$args)
        {
            return \wpAnswer('pll_languages_list', $args, []);
        }

        function pll_is_translated_post_type(...$args)
        {
            return \wpAnswer('pll_is_translated_post_type', $args, true);
        }

        function pll_is_translated_taxonomy(...$args)
        {
            return \wpAnswer('pll_is_translated_taxonomy', $args, true);
        }

        function pll_get_post(...$args)
        {
            return \wpAnswer('pll_get_post', $args, 0);
        }

        function pll_get_term(...$args)
        {
            return \wpAnswer('pll_get_term', $args, 0);
        }

        function pll_get_post_language(...$args)
        {
            return \wpAnswer('pll_get_post_language', $args, false);
        }

        function pll_get_term_language(...$args)
        {
            return \wpAnswer('pll_get_term_language', $args, false);
        }
    }
}
