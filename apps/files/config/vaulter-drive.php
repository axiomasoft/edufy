<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\EdufyLegalHoldDeletionGuard;
use Files\Infrastructure\Vaulter\Permissions\BillingDocumentPermissionDriver;
use Files\Infrastructure\Vaulter\Permissions\CrmSchoolVaultPermissionDriver;
use Files\Infrastructure\Vaulter\Permissions\SchoolMaterialsPermissionDriver;
use Files\Infrastructure\Vaulter\Profiles\BillingLegalDocsProfileProvider;
use Files\Infrastructure\Vaulter\Profiles\CrmSchoolVaultProfileProvider;
use Files\Infrastructure\Vaulter\Profiles\SchoolMaterialsProfileProvider;

return [
    'uploads' => [
        'scan' => ['queue' => 'files'],
    ],
    'scan' => [
        'scanner_key' => 'clamav',
        'scanner_version' => env('VAULTER_SCANNER_VERSION', '1.5.5'),
    ],
    'profiles' => [
        'default' => SchoolMaterialsProfileProvider::class,
        'providers' => [BillingLegalDocsProfileProvider::class, CrmSchoolVaultProfileProvider::class],
    ],
    'access' => [
        'permission_driver' => 'edufy_materials',
        'permission_drivers' => [
            'edufy_billing' => BillingDocumentPermissionDriver::class,
            'edufy_crm' => CrmSchoolVaultPermissionDriver::class,
            'edufy_materials' => SchoolMaterialsPermissionDriver::class,
        ],
    ],
    'deletion' => [
        'guard' => EdufyLegalHoldDeletionGuard::class,
    ],
    'downloads' => [
        'delivery_mode' => 'strict',
        'direct_ttl_seconds' => 300,
        'inline_mime_types' => ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'],
    ],
    'features' => [
        'grants' => true,
        'activity' => true,
        'changes' => true,
        'share_links' => false,
        'public_listing' => false,
    ],
];
