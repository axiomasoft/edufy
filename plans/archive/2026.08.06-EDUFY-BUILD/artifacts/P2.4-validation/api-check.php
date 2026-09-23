<?php
require dirname(__DIR__, 4).'/vendor/autoload.php';
$required = [\AzGuard\Context\AuthorizationContext::class, \AzGuard\Contracts\ContextGuard::class, \AzGuard\Contracts\PermissionLayer::class, \AzGuard\Contracts\ContextGrantBuilderFactory::class];
foreach ($required as $type) {
    $exists = class_exists($type) || interface_exists($type);
    echo $type.': '.($exists ? 'present' : 'MISSING').PHP_EOL;
    if (!$exists) { exit(1); }
}
