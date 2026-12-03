<?php

declare(strict_types=1);
// tests/bootstrap.php

// Patchwork must be loaded BEFORE composer autoload so it can hook function
// redefinitions that Brain\Monkey uses at runtime. Pre-existing test files
// (TransportTest, MailerooClientTest, etc.) define WP function stubs at file
// scope via `if (!function_exists('...'))` — if those run before Patchwork is
// initialized, Patchwork throws DefinedTooEarly.
$patchwork = __DIR__ . '/../vendor/antecedent/patchwork/Patchwork.php';
if (file_exists($patchwork)) {
    require_once $patchwork;
}

// Composer autoload (plugin root)
$autoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

// Brain\Monkey defines add_action/add_filter lazily, on Monkey\setUp(). Several
// pre-existing test files declare no-op stubs for them at file scope behind
// `function_exists` — and PHPUnit loads every test file before running any test,
// so those stubs win and hook assertions (Monkey\Filters\expectAdded etc.) go
// unheard. Loading Monkey's versions here means Monkey wins and the stubs
// no-op themselves instead.
$monkeyHooks = __DIR__ . '/../vendor/brain/monkey/inc/wp-hook-functions.php';
if (file_exists($monkeyHooks)) {
    require_once $monkeyHooks;
}

// Define plugin root for convenience
if (!defined('PLUGIN_ROOT')) {
    define('PLUGIN_ROOT', dirname(__DIR__));
}

// Try to load the WordPress tests suite for Integration tests if available
$wpTestsDir = getenv('WP_TESTS_DIR');
if ($wpTestsDir && is_dir($wpTestsDir)) {
    // Load WP test functions
    require_once $wpTestsDir . '/includes/functions.php';

    tests_add_filter('muplugins_loaded', function (): void {
        // Load the plugin as WP would
        require PLUGIN_ROOT . '/dp-email-newsletter.php';
    });

    // Load the WordPress testing environment
    require_once $wpTestsDir . '/includes/bootstrap.php';
}
