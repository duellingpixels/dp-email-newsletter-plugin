<?php

declare(strict_types=1);

use DpemailWP\Core\Activator;
use DpemailWP\Core\Deactivator;
use DpemailWP\Plugin;

/**
 * Plugin Name: Email Newsletters by Duelling Pixels
 * Plugin URI: https://github.com/duellingpixels/dp-email-newsletter-plugin
 * Description: Route WordPress emails through Maileroo API with analytics and newsletter functionality.
 * Version: 2.10.25
 * Requires at least: 6.0
 * Requires PHP: 8.2
 * Author: Duelling Pixels
 * Author URI: https://duellingpixels.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dp-email-newsletter
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

// Plugin constants
define('DPEMAIL_WP_VERSION', '2.10.25');
define('DPEMAIL_WP_PATH', plugin_dir_path(__FILE__));
define('DPEMAIL_WP_URL', plugin_dir_url(__FILE__));
define('DPEMAIL_WP_BASENAME', plugin_basename(__FILE__));

// Migration constants
define('DPEMAIL_WP_MIGRATION_VERSION', '2.10.16');
define('DPEMAIL_WP_SUPPORTS_MAILEROO', true);

// Composer autoload (if present)
if (file_exists(DPEMAIL_WP_PATH . 'vendor/autoload.php')) {
    require_once DPEMAIL_WP_PATH . 'vendor/autoload.php';
}

// Load bundled Action Scheduler. AS uses a version-contest loader — if the standalone
// plugin or WooCommerce has already registered a newer version, that version wins.
if (file_exists(DPEMAIL_WP_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php')) {
    require_once DPEMAIL_WP_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
}

/**
 * Tolerant number formatter used throughout the plugin's admin views.
 *
 * With declare(strict_types=1) in every source file, calling PHP's internal
 * number_format() with a string-from-$wpdb value throws a TypeError on PHP 8+.
 * This helper takes mixed input, coerces to float, and delegates.
 * Accepts the full number_format signature for drop-in replacement.
 *
 * Guard prevents fatal redeclaration if the plugin folder is duplicated (e.g.
 * during an update that leaves both the old and new folder temporarily active).
 *
 * @param mixed $number
 */
if (!function_exists('dpemail_num')) {
    function dpemail_num($number, int $decimals = 0, string $decimal_separator = '.', string $thousands_separator = ','): string
    {
        return number_format((float) $number, $decimals, $decimal_separator, $thousands_separator);
    }
}

// Fallback PSR-4 autoloader for this plugin's namespace if Composer isn't available
spl_autoload_register(function ($class): void {
    $prefix = 'DpemailWP\\';
    $base_dir = __DIR__ . '/src/';
    $len = strlen($prefix);
    if (strncmp($prefix, (string) $class, $len) !== 0) {
        return;
    }
    $relative_class = substr((string) $class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

// Initialize plugin
function dpemail_wp_init(): void
{
    $plugin = new Plugin(__FILE__);
    $plugin->run();
}
add_action('plugins_loaded', 'dpemail_wp_init');

// Activation/Deactivation hooks
// Ensure core hook classes are available even without Composer
if (!class_exists(Activator::class)) {
    require_once DPEMAIL_WP_PATH . 'src/Core/Activator.php';
}
if (!class_exists(Deactivator::class)) {
    require_once DPEMAIL_WP_PATH . 'src/Core/Deactivator.php';
}
register_activation_hook(__FILE__, Activator::activate(...));
register_deactivation_hook(__FILE__, Deactivator::deactivate(...));
// Run pending migrations after an in-place plugin update. Admin-only first
// touch: avoids a frontend latency spike; cron/webhook-only traffic is
// covered by the runtime new-then-legacy fallback reads until then.
add_action('admin_init', Activator::maybe_upgrade(...));
