<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Files\Contracts\FileBytes;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    $files = File::query()->get();

    return ['files' => $files->map(fn (File $f): array => [
        'id' => $f->id, 'sha256' => $f->sha256, 'object' => $f->attachable_id,
        'bytes_sha256' => hash('sha256', app(FileBytes::class)->get($f->storage_key)),
    ])->all(), 'uploads' => UploadIntent::query()->where('scope_id', $input['school'])->count()];
});
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login] + $result, JSON_THROW_ON_ERROR);
