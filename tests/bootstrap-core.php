<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 autoloader so the framework-free core tests can run
 * without composer/vendor:
 *
 *   phpunit --bootstrap tests/bootstrap-core.php tests/Core
 *
 * (With composer installed, vendor/autoload.php provides the same
 * mappings via composer.json and this file is not needed.)
 */

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Rupirate\\Negotiate\\Tests\\' => __DIR__ . '/',
        'Rupirate\\Negotiate\\' => __DIR__ . '/../src/',
    ];
    foreach ($prefixes as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            $file = $baseDir . $relative;
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});
