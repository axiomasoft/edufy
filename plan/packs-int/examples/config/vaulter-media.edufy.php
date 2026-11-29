<?php

declare(strict_types=1);

use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Models\Cas\Blob;

/**
 * Эталон конфигурации Vaulter Media для apps/files/config/vaulter-media.php.
 *
 * ВАЖНО:
 * 1. Ключи соответствуют строго packages/media/config/vaulter-media.php.
 * 2. Изоляция дедупликации задаётся СТРОГО через `dedup.scope = 'tenant'` (значение `'global'` не существует
 *    в upstream и запрещено архитектурно — одинаковые байты НИКОГДА не шарятся между тенантами).
 * 3. Host SPI шифрования, антивируса и подписанных URL НЕ задаются произвольными ключами в этом файле;
 *    они привязываются в контейнере внутри FilesServiceProvider:
 *    - `Vaulter\Media\Encryption\KeyManagementPort` -> `Files\Infrastructure\Vaulter\EdufyKeyManagementPort`
 *      (включает сегментированное XChaCha20-Poly1305 шифрование через ext-sodium с хранением v_blobs.wrapped_dek)
 *    - `Vaulter\Media\Contracts\Cas\ContentScanner` -> `Vaulter\Media\Content\ClamAvContentScanner` (prod, clamd >= 1.5.5)
 *      или детерминированный `Files\Infrastructure\Vaulter\DeterministicTestScanner` (только testing/local)
 *    - `Vaulter\Media\Contracts\Cas\DirectContentUrlSigner` -> `Files\Infrastructure\Vaulter\S3DirectContentUrlSigner`
 *      (используется ТОЛЬКО для незашифрованных публичных/учебных блобов с encryption_key_id === null;
 *      для зашифрованных блобов ContentDelivery::directUrl() принудительно отказывает!)
 */
return [
    'disk' => env('VAULTER_DISK', 'files_cas'),

    // Допустимые значения upstream: 'tenant' | 'drive' | 'off'. В Edufy строго 'tenant'.
    'dedup' => [
        'scope' => env('VAULTER_DEDUP_SCOPE', 'tenant'),
    ],

    'gc' => [
        'grace_hours' => (int) env('VAULTER_GC_GRACE_HOURS', 24),
        // Орфанные staged/unpinned объекты (например, после сбоя между stage/commit и SQL-фиксацией wire-команды)
        // вычищаются планировщиком vaulter:blobs:gc по истечении orphan_grace_hours.
        'orphan_grace_hours' => (int) env('VAULTER_ORPHAN_GRACE_HOURS', 24),
    ],

    'scrub' => [
        'limit' => (int) env('VAULTER_SCRUB_LIMIT', 100),
        'max_bytes' => env('VAULTER_SCRUB_MAX_BYTES') !== null ? (int) env('VAULTER_SCRUB_MAX_BYTES') : null,
        'max_seconds' => env('VAULTER_SCRUB_MAX_SECONDS') !== null ? (int) env('VAULTER_SCRUB_MAX_SECONDS') : null,
    ],

    'schedule' => [
        'blobs_gc' => 'dailyAt:04:00',
        'blobs_reconcile' => 'weeklyOn:0,04:30',
    ],

    'content_store' => Sha256ContentStore::class,
    'storage_driver' => FlysystemStorageDriver::class,
    'blob_store' => BlobStore::class,

    'models' => [
        'blob' => Blob::class,
    ],
];
