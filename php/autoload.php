<?php

// For projects that do not use Composer.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Jofotara\\')) {
        $file = __DIR__ . '/src/' . substr($class, 9) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
