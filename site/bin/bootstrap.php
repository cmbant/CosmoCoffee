<?php
declare(strict_types=1);

// Shared bootstrap for CLI scripts: loads config (--config=path, $COSMO_CONFIG, config.php, else config.dev.php).
require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

function cosmo_cli_config(array $argv): array
{
    foreach ($argv as $a) {
        if (str_starts_with($a, '--config=')) {
            return require substr($a, 9);
        }
    }
    $root = dirname(__DIR__);
    $path = getenv('COSMO_CONFIG') ?: (is_file($root . '/config.php') ? $root . '/config.php' : $root . '/config.dev.php');
    return require $path;
}

function cosmo_opt(array $argv, string $name, ?string $default = null): ?string
{
    foreach ($argv as $a) {
        if ($a === '--' . $name) {
            return '1';
        }
        if (str_starts_with($a, '--' . $name . '=')) {
            return substr($a, strlen($name) + 3);
        }
    }
    return $default;
}
