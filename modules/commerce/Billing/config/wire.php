<?php

declare(strict_types=1);

$publicHash = env('COMMERCE_PUBLIC_CREDENTIAL_SHA256');

return [
    'credentials' => is_string($publicHash) && $publicHash !== '' ? [[
        'caller' => 'public',
        'sha256' => $publicHash,
        'operations' => ['commerce.entitlements.check_many', 'commerce.storefront.catalog'],
    ]] : [],
];
