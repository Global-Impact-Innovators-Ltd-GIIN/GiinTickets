<?php
// GIIN Ticketing System - bootstrap for every entry point.
// Loads config, starts the session, connects the database, registers the
// autoloader. No em dashes or en dashes in this file.

declare(strict_types=1);

define('GTS_ROOT', dirname(__DIR__));
define('GTS_PUBLIC', __DIR__);

$configFile = GTS_ROOT . '/config/config.php';
// Test override: tests/smoke.php writes a throwaway config for one run
// and hands it to the built in servers it spawns, so those servers read
// the run's test database instead of the live config. Only a file that
// exists is used; a missing or empty value falls back to the normal
// config below. Nothing on a live install sets this variable.
$overrideFile = getenv('GTS_CONFIG_FILE');
if (is_string($overrideFile) && $overrideFile !== '' && file_exists($overrideFile)) {
    $configFile = $overrideFile;
}
if (!file_exists($configFile)) {
    $configFile = GTS_ROOT . '/config/config.example.php';
}
$config = require $configFile;

date_default_timezone_set('Africa/Monrovia');
error_reporting(E_ALL);
ini_set('display_errors', '0');

spl_autoload_register(function (string $class): void {
    $prefix = 'GTS\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = GTS_ROOT . '/src/' . $relative . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

use GTS\Lib\Database;

session_name($config['session_name'] ?? 'GTSSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

Database::connect($config['db']);

function gts_config(string $key = null)
{
    global $config;
    if ($key === null) {
        return $config;
    }
    return $config[$key] ?? null;
}
