<?php

declare(strict_types=1);

// Tools-side autoload for packages/wire (A5.1): tools/vendor (opis/json-schema, guzzle) + Edufy\Wire PSR-4 from the source tree.
require dirname(__DIR__, 2).'/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Edufy\\Wire\\')) {
        $file = dirname(__DIR__, 3).'/packages/wire/src/'.str_replace('\\', '/', substr($class, 11)).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
