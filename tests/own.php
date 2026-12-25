<?php

// With FACTORIOX set to a folder, its classes are tested in this process instead of the installed ones. To be loaded after the
// autoloader and before the panel starts. The provider stays the installed one: it brings the routes and the settings, which name
// the classes that are then read from that folder.
declare(strict_types=1);

$code = getenv('FACTORIOX') ?: null;
if ($code !== null) {
    spl_autoload_register(static function (string $class) use ($code): void {
        if (str_starts_with($class, 'Factorio\\') && ! str_ends_with($class, 'Provider') && is_file($file = "$code/php/".substr($class, 9).'.php')) {
            require $file;
        }
    }, true, true);
}
