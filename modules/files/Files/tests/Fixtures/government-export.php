<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Files\Application\Scans\ScanRecords;
use Files\Contracts\AntivirusScanner;
use Files\Contracts\FileBytes;
use Files\Contracts\FileData;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Files\Infrastructure\Scan\ScanFileVersionJob;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    if (($input['action'] ?? '') === 'scan_fixture') {
        // Explicit test scanner: storage/actor/permission/HTTP apps remain real. No production provider is claimed.
        app()->bind(AntivirusScanner::class, fn () => new class implements AntivirusScanner
        {
            public function scan(FileData $file): ScanStatus
            {
                return ScanStatus::Clean;
            }
        });
        (new ScanFileVersionJob($input['file'], $input['school']))->handle(app(ScanRecords::class), app(TenantContext::class));
    }
    $files = File::query()->get();

    return ['files' => $files->map(fn (File $f): array => [
        'id' => $f->id, 'sha256' => $f->sha256, 'scan' => $f->scan_status->value, 'object' => $f->attachable_id,
        'bytes_sha256' => hash('sha256', app(FileBytes::class)->get($f->storage_key)),
    ])->all(), 'uploads' => UploadIntent::query()->where('scope_id', $input['school'])->count()];
});
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login] + $result, JSON_THROW_ON_ERROR);
