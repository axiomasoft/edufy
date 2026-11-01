<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Files\Contracts\FileBytes;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$accounts = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS') ?: '[]', true, flags: JSON_THROW_ON_ERROR);
if (($input['action'] ?? null) !== 'create' || ! in_array($input['actor'] ?? null, $accounts, true)
    || ! in_array($input['school'] ?? null, ['01920000-0000-7000-8000-000000000011', '01920000-0000-7000-8000-000000000012'], true)
    || ! Str::isUuid($input['message'] ?? '') || ! is_int($input['revision'] ?? null) || $input['revision'] < 1) {
    throw new RuntimeException('Only this isolated run\'s synthetic Files objects may be prepared.');
}
app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), static function () use ($input): void {
    $key = 'chatom-synthetic/'.Str::uuid7();
    $bytes = 'SYNTHETIC-FILES-OWNER-BYTES';
    app(FileBytes::class)->put(key: $key, bytes: $bytes);
    $file = File::factory()->create([
        'school_id' => $input['school'], 'uploaded_by' => $input['actor'], 'disk' => 'files',
        'storage_key' => $key, 'original_name' => 'SYNTHETIC-OWNER-FILE.txt', 'mime' => 'text/plain',
        'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        'owner_service' => 'community', 'attachable_type' => 'messenger_message', 'attachable_id' => $input['message'],
        'owner_purpose' => 'downloads.authorize', 'expected_object_revision' => $input['revision'],
    ]);
    echo json_encode(['id' => $file->id, 'sha256' => $file->sha256,
        'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
});
