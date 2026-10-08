<?php

// Diagnostic only; no product load, named declaration, or state reset.
$ini = [];
foreach (['auto_prepend_file', 'auto_append_file', 'opcache.preload', 'opcache.enable_cli', 'opcache.file_cache', 'zend.multibyte', 'zend.script_encoding', 'disable_functions'] as $key) {
    $ini[$key] = ini_get($key);
}
$classes = [];
foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $name) {
    if (! (new ReflectionClass($name))->isInternal()) {
        $classes[] = $name;
    }
}
echo json_encode([
    'schema_version' => 1,
    'php_version' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'ini' => $ini,
    'included_files' => get_included_files(),
    'user_functions' => get_defined_functions()['user'],
    'user_classes' => $classes,
    'autoloaders' => count(spl_autoload_functions()),
    'wrappers' => stream_get_wrappers(),
    'extensions' => get_loaded_extensions(),
    'composer_files_guard' => [
        'present' => array_key_exists('__composer_autoload_files', $GLOBALS),
        'type' => array_key_exists('__composer_autoload_files', $GLOBALS) ? get_debug_type($GLOBALS['__composer_autoload_files']) : null,
    ],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
