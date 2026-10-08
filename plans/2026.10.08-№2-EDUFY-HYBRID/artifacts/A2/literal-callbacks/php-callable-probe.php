<?php
declare(strict_types=1);

namespace CallbackWitness {
    use function strlen as imported_length;
    use function call_user_func as invoke;
    function local_target(string $value): int {
        $GLOBALS['literal_callback_effects']++;
        return strlen($value) + 10;
    }
    if (false) {
        function absent_conditional(): void { $GLOBALS['literal_callback_effects']++; }
    }
    function outer_declaration(): void {
        function absent_nested(): void { $GLOBALS['literal_callback_effects']++; }
    }
    function shadow_dispatcher(): string { return 'local'; }

    $GLOBALS['literal_callback_effects'] = 0;
    $cases = [];
    $run = static function (string $id, \Closure $callback) use (&$cases): void {
        $before = $GLOBALS['literal_callback_effects'];
        try {
            $cases[$id] = ['value' => $callback(), 'exception' => null];
        } catch (\Throwable $error) {
            $cases[$id] = ['value' => null, 'exception' => $error::class, 'message' => $error->getMessage()];
        }
        $cases[$id]['callback_effects'] = $GLOBALS['literal_callback_effects'] - $before;
    };
    $run('native', static fn () => call_user_func('strlen', 'abc'));
    $run('native_array', static fn () => call_user_func_array('strlen', ['abc']));
    $run('native_case', static fn () => call_user_func('StRlEn', 'abc'));
    $run('leading_separator', static fn () => call_user_func('\strlen', 'abc'));
    $run('double_separator', static fn () => call_user_func('\\\\strlen', 'abc'));
    $run('literal_ignores_alias', static fn () => call_user_func('imported_length', 'abc'));
    $run('literal_ignores_namespace', static fn () => call_user_func('local_target', 'abc'));
    $run('explicit_source', static fn () => call_user_func('CallbackWitness\local_target', 'abc'));
    $run('imported_dispatcher', static fn () => invoke('strlen', 'abc'));
    $run('named_callback', static fn () => call_user_func(callback: 'strlen', string: 'abc'));
    $run('named_array_dispatcher', static fn () => call_user_func_array(callback: 'strlen', args: ['abc']));
    $run('named_array_keys', static fn () => call_user_func_array('strlen', ['string' => 'abc']));
    $run('conditional_absent', static fn () => call_user_func('CallbackWitness\absent_conditional'));
    $run('nested_absent', static fn () => call_user_func('CallbackWitness\absent_nested'));
    $run('language_construct', static fn () => call_user_func('eval', 'return 1;'));
    $run('empty', static fn () => call_user_func(''));
    $run('whitespace', static fn () => call_user_func(' strlen', 'abc'));
    $run('nul', static fn () => call_user_func("strlen\0", 'abc'));
    $run('method_string', static fn () => call_user_func('MissingClass::method'));
    $run('dynamic_dispatcher', static fn () => ('call_user_func')('strlen', 'abc'));
    $run('forward_define', static fn () => call_user_func('define', 'A2_LITERAL_CALLBACK_FORWARD', 1));
    $run('forward_dispatcher', static fn () => call_user_func('call_user_func', 'strlen', 'abc'));
    $cases['forward_define']['constant_created'] = defined('A2_LITERAL_CALLBACK_FORWARD');
    echo json_encode(['php_version' => PHP_VERSION, 'cases' => $cases,
        'limits' => 'Standalone callback fixture; no product/autoload/DB; sentinel counts only this fixture callback body.'], JSON_THROW_ON_ERROR)."\n";
}
