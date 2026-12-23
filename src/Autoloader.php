<?php
declare(strict_types=1);
namespace Reals;

/** Minimální PSR-4 autoloader pro jmenný prostor Reals\ (funguje i bez Composeru). */
final class Autoloader {
    public static function register(string $baseDir): void {
        spl_autoload_register(static function (string $class) use ($baseDir): void {
            $prefix = 'Reals\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
            if (is_readable($file)) {
                require_once $file;
            }
        });
    }
}
