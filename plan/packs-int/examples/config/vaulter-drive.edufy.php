<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\Access\BillingDocsPermissionDriver;
use Files\Infrastructure\Vaulter\Access\CrmVaultPermissionDriver;
use Files\Infrastructure\Vaulter\Access\SchoolMaterialsPermissionDriver;
use Files\Infrastructure\Vaulter\Profiles\BillingLegalDocsProfileProvider;
use Files\Infrastructure\Vaulter\Profiles\CrmSchoolVaultProfileProvider;
use Files\Infrastructure\Vaulter\Profiles\SchoolMaterialsProfileProvider;
use Vaulter\Drive\Access\Drivers\DatabasePermissionDriver;
use Vaulter\Drive\Access\Drivers\GatePermissionDriver;
use Vaulter\Drive\Access\Drivers\SpatiePermissionDriver;
use Vaulter\Drive\Models\Access\NodeGrant;
use Vaulter\Drive\Models\Activity\Activity;
use Vaulter\Drive\Models\Content\ScanBackfillRun;
use Vaulter\Drive\Models\Content\ScanEvidenceRecord;
use Vaulter\Drive\Models\Content\ScanObligation;
use Vaulter\Drive\Models\Content\ScanPolicyState;
use Vaulter\Drive\Models\Content\ScanRequest;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\File;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\FileRevisionBlob;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Models\Sharing\NodeShare;
use Vaulter\Drive\Models\Uploads\UploadPart;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Support\RandomShareTokenGenerator;
use Vaulter\Drive\Testing\NullPermissionDriver;

/**
 * Эталон конфигурации Vaulter Drive для apps/files/config/vaulter-drive.php.
 *
 * ВАЖНО:
 * 1. Содержит ИСКЛЮЧИТЕЛЬНО ключи packages/drive/config/vaulter-drive.php (нулевое смешение с Core/Media).
 * 2. Профили регистрируются через подклассы `Vaulter\Drive\Profiles\ProfileProvider` (а НЕ через
 *    несуществующий класс DriveProfile и НЕ как плоские массивы опций):
 *    - `billing_legal_docs` (BillingLegalDocsProfileProvider)
 *    - `crm_school_vault`   (CrmSchoolVaultProfileProvider)
 *    - `school_materials`   (SchoolMaterialsProfileProvider)
 * 3. `downloads.delivery_mode = 'strict'` — глобальный безопасный дефолт:
 *    - Зашифрованные блобы (`v_blobs.encryption_key_id IS NOT NULL`, включая billing_legal_docs и
 *      crm_school_vault) ВСЕГДА отдаются через авторизованный дешифрующий stream-grant сервиса Files,
 *      поскольку `Vaulter\Drive\Content\ContentDelivery::directUrl()` принудительно отказывает для
 *      зашифрованных блобов.
 *    - Прямые подписанные S3 URL (`direct_ttl_seconds <= 300`, отказ на >300s) допустимы ТОЛЬКО для
 *      явно незашифрованных учебных материалов (`school_materials`, `encryption_key_id === null`).
 * 4. `Vaulter\Drive\Contracts\Access\NodeDeletionGuard` -> `EdufyLegalHoldDeletionGuard`
 *    привязывается в контейнере внутри FilesServiceProvider.
 */
return [
    'profiles' => [
        'default' => SchoolMaterialsProfileProvider::class,
        'providers' => [
            BillingLegalDocsProfileProvider::class,
            CrmSchoolVaultProfileProvider::class,
            SchoolMaterialsProfileProvider::class,
        ],
    ],

    'scan' => [
        'mode' => 'blocking',
        'required' => true,
        // Конкретная реализация ContentScanner резолвится через DI-контейнер FilesServiceProvider
        // (ClamAvContentScanner с clamd >= 1.5.5 в production; детерминированный тестовый сканер в testing).
        'scanner' => null,
        'scanner_key' => env('VAULTER_SCANNER_KEY', 'clamav'),
        'scanner_version' => env('VAULTER_SCANNER_VERSION', '1.5.5'),
        'policy_version' => env('VAULTER_SCAN_POLICY_VERSION', '2026-11-v1'),
        'rollout_key' => env('VAULTER_SCAN_ROLLOUT_KEY', 'edufy-files-scan-v1'),
    ],

    'features' => [
        'grants' => true,
        'activity' => true,
        'changes' => true,
        'share_links' => false,
        'public_listing' => false,
    ],

    'drives' => [
        // Запрещаем каскадное удаление Drive при удалении владельца: требуется явная проверка att_legal_holds.
        'delete_with_owner' => false,
    ],

    'access' => [
        'permission_driver' => env('VAULTER_PERMISSION_DRIVER', 'edufy_school_materials'),
        'permission_drivers' => [
            'database' => DatabasePermissionDriver::class,
            'gate' => GatePermissionDriver::class,
            'spatie' => SpatiePermissionDriver::class,
            'null' => NullPermissionDriver::class,
            // Edufy host permission drivers, выбираемые на уровне ProfileProvider::profile()
            'edufy_billing_docs' => BillingDocsPermissionDriver::class,
            'edufy_crm_vault' => CrmVaultPermissionDriver::class,
            'edufy_school_materials' => SchoolMaterialsPermissionDriver::class,
        ],
        'gate' => [
            'abilities' => [
                'previewer' => 'vaulter.preview',
                'reader' => 'vaulter.view',
                'commenter' => 'vaulter.comment',
                'writer' => 'vaulter.edit',
                'organizer' => 'vaulter.organize',
                'owner' => 'vaulter.manage',
            ],
            'super_ability' => 'vaulter.super',
            'create_ability' => 'vaulter.create',
        ],
        'spatie' => [
            'permissions' => [
                'previewer' => 'vaulter.preview',
                'reader' => 'vaulter.view',
                'commenter' => 'vaulter.comment',
                'writer' => 'vaulter.edit',
                'organizer' => 'vaulter.organize',
                'owner' => 'vaulter.manage',
            ],
            'super_permission' => 'vaulter.super',
            'create_permission' => 'vaulter.create',
            'teams' => false,
            'role_subject_type' => 'role',
            'team_subject_type' => 'team',
        ],
    ],

    'listing' => [
        'scan_budget' => 1000,
    ],

    'sharing' => [
        'token_generator' => RandomShareTokenGenerator::class,
        'url_base' => '/share',
        'prefix_length' => 8,
        'default_ttl_hours' => 72,
        'max_ttl_hours' => 720,
    ],

    'downloads' => [
        // По умолчанию строгая потоковая выдача с проверкой ACL, scan evidence и дешифрованием на лету.
        'delivery_mode' => env('VAULTER_DELIVERY_MODE', 'strict'),
        // Политика TTL: строго 1..300s (значение > 300s отклоняется с ошибкой валидации, НЕ обрезается молча!).
        'direct_ttl_seconds' => (int) env('VAULTER_DIRECT_TTL_SECONDS', 120),
        'inline_mime_types' => [
            'image/png',
            'image/jpeg',
            'image/gif',
            'image/webp',
            'application/pdf',
            'text/plain',
        ],
    ],

    'changes' => [
        'retention_days' => 30,
        'max_page_size' => 1000,
        'key_generation' => 1,
        'cursor_max_age_seconds' => 86400,
    ],

    'handlers' => [],

    'uploads' => [
        'scan' => [
            'required' => true,
            'mode' => 'blocking',
            'scanner' => null,
            'scanner_key' => env('VAULTER_SCANNER_KEY', 'clamav'),
            'scanner_version' => env('VAULTER_SCANNER_VERSION', '1.5.5'),
            'policy_version' => env('VAULTER_SCAN_POLICY_VERSION', '2026-11-v1'),
            'rollout_key' => env('VAULTER_SCAN_ROLLOUT_KEY', 'edufy-files-scan-v1'),
            'queue' => env('VAULTER_SCAN_QUEUE', 'files-scan'),
            'lease_seconds' => 120,
            'scanner_timeout_seconds' => 60,
            'max_attempts' => 5,
            'publish_cooldown_seconds' => 30,
            'recovery_batch' => 100,
            'cleanup_batch' => 100,
        ],
        'max_file_size' => (int) env('VAULTER_UPLOAD_MAX_BYTES', 524_288_000), // 500 MiB
        'allowed_mime_types' => [],
        'resumable' => [
            'enabled' => (bool) env('VAULTER_UPLOAD_TUS_ENABLED', true),
            'chunk_size' => (int) env('VAULTER_UPLOAD_CHUNK_SIZE', 8_388_608),
            'max_chunk_size' => (int) env('VAULTER_UPLOAD_MAX_CHUNK_BYTES', 67_108_864),
            'session_ttl_hours' => (int) env('VAULTER_UPLOAD_SESSION_TTL_HOURS', 24),
            'complete_timeout_seconds' => (int) env('VAULTER_UPLOAD_COMPLETE_TIMEOUT_SECONDS', 60),
            'max_active_sessions_per_actor' => (int) env('VAULTER_UPLOAD_MAX_ACTIVE_SESSIONS', 20),
            'metadata' => [
                'allowed_keys' => ['filename', 'filetype', 'name', 'mime_type'],
                'max_value_length' => 512,
            ],
        ],
    ],

    'trash' => [
        // Перекрывается per-profile (для billing_legal_docs дополнительно действует att_legal_holds на 402-ФЗ).
        'retention_days' => 30,
    ],

    'schedule' => [
        'changes_prune' => 'dailyAt:03:20',
        'uploads_sweep' => 'hourlyAt:15',
        // Вызывает Vaulter\Drive\Console\PurgeTrashCommand (packages/drive/src/Console/PurgeTrashCommand.php),
        // проходящую через PurgeNodeAction + NodeDeletionGuard.
        'trash_purge' => 'dailyAt:03:30',
        'drives_purge' => 'hourlyAt:25',
        'revisions_prune' => 'dailyAt:03:40',
        'scan_reconcile' => 'everyFiveMinutes',
        'drives_recount' => null,
    ],

    'models' => [
        'drive' => Drive::class,
        'node' => Node::class,
        'file' => File::class,
        'scan_obligation' => ScanObligation::class,
        'scan_request' => ScanRequest::class,
        'scan_evidence' => ScanEvidenceRecord::class,
        'scan_policy_state' => ScanPolicyState::class,
        'scan_backfill_run' => ScanBackfillRun::class,
        'file_revision' => FileRevision::class,
        'file_revision_blob' => FileRevisionBlob::class,
        'grant' => NodeGrant::class,
        'node_share' => NodeShare::class,
        'activity' => Activity::class,
        'upload_session' => UploadSession::class,
        'upload_part' => UploadPart::class,
    ],
];
