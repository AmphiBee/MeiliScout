<?php

declare(strict_types=1);

/**
 * Plugin Name: MeiliScout
 * Plugin URI: https://github.com/Pollora/MeiliScout
 * Description: Meilisearch integration for WordPress with a modular approach
 * Version: 3.2.0
 * Requires at least: 6.6
 * Requires PHP: 8.3
 * Author: Pollora
 * Author URI: https://pollora.dev
 * License: MIT
 * Text Domain: meiliscout
 * Domain Path: /languages
 */

use Pollora\MeiliScout\Foundation\Application;

if (! defined('ABSPATH')) {
    exit; // Security: prevent direct access
}

// Define plugin constants
define('MEILISCOUT_DIR_PATH', plugin_dir_path(__FILE__));
define('MEILISCOUT_DIR_URL', plugin_dir_url(__FILE__));
define('MEILISCOUT_VERSION', '3.2.0');

// Load the plugin's own dependencies when it ships them (release zip). Installed
// with Composer as a dependency of the site, the site's autoloader has them.
if (file_exists(__DIR__.'/vendor/autoload.php')) {
    require_once __DIR__.'/vendor/autoload.php';
}

if (! class_exists(Application::class)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>'
            .esc_html__('MeiliScout cannot start: its dependencies are missing. Install the release zip, or run composer install.', 'meiliscout')
            .'</p></div>';
    });

    return;
}

// Initialize and boot the application
$app = new Application;
$app->boot();
