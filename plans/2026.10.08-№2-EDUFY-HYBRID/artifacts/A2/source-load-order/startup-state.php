<?php
declare(strict_types=1);

// Experimental startup observations only; no gate/collector implementation.
$state = [
    'php_version' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'included_files' => get_included_files(),
    'user_functions' => get_defined_functions()['user'],
    'user_classes' => array_values(array_filter(get_declared_classes(), static fn (string $name): bool => !(new ReflectionClass($name))->isInternal())),
    'autoloaders' => count(spl_autoload_functions()),
    'wrappers' => stream_get_wrappers(),
    'extensions' => get_loaded_extensions(),
    'composer_files_guard' => ['present' => array_key_exists('__composer_autoload_files', $GLOBALS), 'type' => array_key_exists('__composer_autoload_files', $GLOBALS) ? get_debug_type($GLOBALS['__composer_autoload_files']) : null],
    'ini' => [],
];
foreach (['auto_prepend_file', 'auto_append_file', 'opcache.preload', 'opcache.enable_cli', 'opcache.file_cache', 'zend.multibyte', 'zend.script_encoding', 'disable_functions'] as $key) {
    $state['ini'][$key] = ini_get($key);
}
$mode = $argv[1] ?? 'startup';
$result = ['mode' => $mode, 'initial_state' => $state];
if ($mode === 'native_prefix') {
    define('LARAVEL_START', microtime(true));
    require_once __DIR__.'/fixtures/compile-after-return.php';
    $result['compile_function'] = source_load_compile();
} elseif ($mode === 'replace_file') {
    class SourceLoadStateVirtualFile
    {
        public $context;
        private string $bytes = '<?php return "virtual-loader";';
        private int $position = 0;
        public function stream_open($path, $mode, $options, &$openedPath): bool { return true; }
        public function stream_read($length): string { $bytes = substr($this->bytes, $this->position, $length); $this->position += strlen($bytes); return $bytes; }
        public function stream_eof(): bool { return $this->position >= strlen($this->bytes); }
        public function stream_stat(): array { return []; }
        public function stream_set_option($option, $arg1, $arg2): bool { return false; }
    }
    $result['disk_hash_before'] = hash_file('sha256', __DIR__.'/fixtures/compile-after-return.php');
    stream_wrapper_unregister('file');
    stream_wrapper_register('file', SourceLoadStateVirtualFile::class);
    $result['wrappers_after_replace'] = stream_get_wrappers();
    $result['virtual_return'] = require __DIR__.'/fixtures/compile-after-return.php';
    $result['compile_function_exists'] = function_exists('source_load_compile');
    $result['mutated_state'] = $state;
    $result['mutated_state']['wrappers'] = stream_get_wrappers();
    $result['mutated_state']['user_classes'] = array_values(array_filter(get_declared_classes(), static fn (string $name): bool => !(new ReflectionClass($name))->isInternal()));
    stream_wrapper_restore('file');
    $result['disk_hash_after'] = hash_file('sha256', __DIR__.'/fixtures/compile-after-return.php');
}
echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
