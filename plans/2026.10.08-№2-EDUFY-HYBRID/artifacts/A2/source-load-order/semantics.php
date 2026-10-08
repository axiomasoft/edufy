<?php
declare(strict_types=1);

// Standalone semantic counterexamples, never a source gate executable/proof.
$mode = $argv[1];
$effects = 0;
$result = [];
switch ($mode) {
    case 'compile_after_return':
        $result['include_return'] = require __DIR__.'/fixtures/compile-after-return.php';
        $result['target'] = source_load_compile();
        break;
    case 'guard_after_return':
        require __DIR__.'/fixtures/guard-after-return.php';
        $result['exists'] = function_exists('source_load_guarded');
        try { source_load_guarded(); } catch (Throwable $error) { $result['exception'] = $error::class; }
        break;
    case 'conditional_absent':
        require __DIR__.'/fixtures/conditional.php';
        $result['exists'] = function_exists('source_load_conditional');
        break;
    case 'guard_reached':
        require __DIR__.'/fixtures/guard-reached.php';
        $result['target'] = source_load_guarded();
        break;
    case 'prior_require':
        require __DIR__.'/fixtures/compile-after-return.php';
        $result['target'] = source_load_compile();
        break;
    case 'prior_require_once':
        require_once __DIR__.'/fixtures/compile-after-return.php';
        require_once __DIR__.'/fixtures/compile-after-return.php';
        $result['target'] = source_load_compile();
        break;
    case 'goto_skip':
        goto skipped;
        require __DIR__.'/fixtures/compile-after-return.php';
        skipped:
        try { source_load_compile(); } catch (Throwable $error) { $result['exception'] = $error::class; }
        break;
    case 'body_before_include':
        function body_before_include(): string { return source_load_compile(); }
        try { body_before_include(); } catch (Throwable $error) { $result['exception_before'] = $error::class; }
        require __DIR__.'/fixtures/compile-after-return.php';
        $result['after'] = body_before_include();
        break;
    case 'composer_guard_preseed':
        $files = ['fixture-id' => __DIR__.'/fixtures/compile-after-return.php'];
        $GLOBALS['__composer_autoload_files']['fixture-id'] = true;
        foreach ($files as $id => $file) {
            if (empty($GLOBALS['__composer_autoload_files'][$id])) {
                $GLOBALS['__composer_autoload_files'][$id] = true;
                require $file;
            }
        }
        $result['listed'] = true;
        $result['exists'] = function_exists('source_load_compile');
        break;
    case 'composer_reentrant':
        final class LoadOrderLoader {
            private static ?object $loader = null;
            public static function getLoader(): object {
                if (self::$loader !== null) { return self::$loader; }
                self::$loader = new stdClass;
                $files = ['first' => __DIR__.'/fixtures/reentrant-first.php',
                    'second' => __DIR__.'/fixtures/compile-after-return.php'];
                foreach ($files as $id => $file) {
                    if (empty($GLOBALS['__composer_autoload_files'][$id])) {
                        $GLOBALS['__composer_autoload_files'][$id] = true;
                        require $file;
                    }
                }
                return self::$loader;
            }
        }
        LoadOrderLoader::getLoader();
        $result['reentrant_observation'] = $GLOBALS['reentrant_observation'];
        $result['after_outer_return'] = function_exists('source_load_compile');
        break;
    case 'bare_relative':
        set_error_handler(static fn (): bool => true);
        $result['include_return'] = include 'compile-after-return.php';
        restore_error_handler();
        $result['exists'] = function_exists('source_load_compile');
        break;
    default:
        throw new LogicException('Unknown fixture mode');
}
$result['callback_effects'] = $effects;
echo json_encode(['php_version' => PHP_VERSION, 'mode' => $mode, 'result' => $result], JSON_THROW_ON_ERROR)."\n";
