<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/*
 * ARCH-07: the harness preset, plus what is optional here. MeiliScout talks to
 * other plugins and to template engines only when the site has them.
 */
/** @var Configuration $config */
$config = require __DIR__.'/vendor/pollora/harness/presets/composer-dependency-analyser.php';

return $config
    // Classes of plugins that are not Composer packages: Query Monitor, Rank Math, Yoast SEO, Timber, and WordPress' own WP
    ->ignoreUnknownClassesRegex('~^(QM_|WPSEO_|RankMath\\\\|Timber\\\\|WP$)~')
    // Blade and Twig templates: used only on a site that already ships the engine
    ->ignoreErrorsOnPackages(['illuminate/contracts', 'twig/twig'], [ErrorType::DEV_DEPENDENCY_IN_PROD])
    // The listing benchmark command is the only code that needs cURL and zlib
    ->ignoreErrorsOnExtensionAndPath('ext-curl', __DIR__.'/src/Listings/Diagnostics/ListingBench.php', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensionAndPath('ext-zlib', __DIR__.'/src/Listings/Diagnostics/ListingBench.php', [ErrorType::SHADOW_DEPENDENCY])
    // Used through its functions, which the analyser does not trace
    ->ignoreErrorsOnPackage('symfony/polyfill-mbstring', [ErrorType::UNUSED_DEPENDENCY]);
