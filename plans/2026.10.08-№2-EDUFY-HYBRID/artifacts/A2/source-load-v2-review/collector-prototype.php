<?php
declare(strict_types=1);
// REVIEW EXPERIMENT ONLY. This is not the production collector or scanner authority.
$state = [
    'schema_version' => 1, 'php_version' => PHP_VERSION, 'sapi' => PHP_SAPI,
    'ini' => [], 'included_files' => get_included_files(),
    'user_functions' => get_defined_functions()['user'],
    'user_classes' => array_values(array_filter(array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()), static fn (string $name): bool => !(new ReflectionClass($name))->isInternal())),
    'autoloaders' => count(spl_autoload_functions()),
    'wrappers' => stream_get_wrappers(), 'extensions' => get_loaded_extensions(),
    'composer_files_guard' => ['present' => array_key_exists('__composer_autoload_files', $GLOBALS), 'type' => array_key_exists('__composer_autoload_files', $GLOBALS) ? get_debug_type($GLOBALS['__composer_autoload_files']) : null],
];
foreach (['auto_prepend_file', 'auto_append_file', 'opcache.preload', 'opcache.enable_cli', 'opcache.file_cache', 'zend.multibyte', 'zend.script_encoding', 'disable_functions'] as $key) {
    $state['ini'][$key] = ini_get($key);
}
echo json_encode($state, JSON_THROW_ON_ERROR)."\n";
