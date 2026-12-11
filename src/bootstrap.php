<?php
// Autoloader and configuration for the ImmGen Data Browser API (PHP).

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'ImmGen\\Api\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/**
 * Configuration array. Read from the file named by the IMMGEN_CONFIG environment
 * variable, else php/config.php (kept outside the web root; see config.example.php).
 */
function immgen_config(): array
{
    static $config = null;
    if ($config === null) {
        $file = getenv('IMMGEN_CONFIG') ?: dirname(__DIR__) . '/config.php';
        if (!is_file($file)) {
            throw new RuntimeException("Configuration file not found: $file (copy config.example.php to config.php)");
        }
        $config = require $file;
        $config += [
            'base_path' => '/api',
            'base_url' => '',
            'cache_dir' => dirname(__DIR__) . '/cache',
            'cache_max_age' => 86400,
            'svg_converter' => [],
        ];
    }
    return $config;
}

// Http.php also defines Response and Params.
require_once __DIR__ . '/Http.php';
