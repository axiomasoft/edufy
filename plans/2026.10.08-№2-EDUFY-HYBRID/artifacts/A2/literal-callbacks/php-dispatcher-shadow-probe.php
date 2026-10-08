<?php
declare(strict_types=1);
namespace ShadowNativeDispatcher;
$effects = 0;
function call_user_func(...$args): string {
    $GLOBALS['effects']++;
    return 'namespace-shadow';
}
$shadow = call_user_func('strlen', 'abc');
$forward = \call_user_func('ShadowNativeDispatcher\forward_declared');
function forward_declared(): string {
    $GLOBALS['effects']++;
    return 'same-file-forward';
}
echo json_encode(['php_version' => PHP_VERSION, 'shadow' => $shadow, 'forward' => $forward,
    'callback_effects' => $effects], JSON_THROW_ON_ERROR)."\n";
