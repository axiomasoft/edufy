<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Server\WireKernel;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\CreateUpload;
use Files\Contracts\FileBytes;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'wire') {
    if (isset($input['barrier'])) {
        DB::listen(function ($query) use ($input): void {
            if (str_starts_with($query->sql, 'INSERT INTO "att_wire_commands"')) {
                file_put_contents($input['barrier'].'.ready', 'execution fence held before commit');
                $deadline = microtime(true) + 10;
                while (! is_file($input['barrier'].'.release') && microtime(true) < $deadline) {
                    usleep(10_000);
                }
                if (! is_file($input['barrier'].'.release')) {
                    throw new RuntimeException('Prepare execution barrier timed out.');
                }
            }
        });
    }
    $response = app(WireKernel::class)->handle('POST', '/internal/v1/attachments/prepare',
        ['authorization' => 'Bearer '.$input['bearer']], json_encode($input['envelope'], JSON_THROW_ON_ERROR));
    echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login, 'status' => $response->status,
        'body' => $response->body], JSON_THROW_ON_ERROR);

    return;
}
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    if ($input['action'] === 'accept') {
        // Explicit accepted documentary fixture: real byte intake/hash/version, not the separate applicant staging protocol.
        $bytes = "Government immutable documentary fixture\n";
        $upload = app(CreateUpload::class)->execute('government', 'government.vetting.basis', 'application/pdf',
            strlen($bytes), hash('sha256', $bytes), 'ministry', $input['ministry'], CallContext::uuid());
        $file = app(AcceptBytes::class)->execute($upload->id, $bytes, 'government');

        return ['file' => $file->id, 'sha256' => $file->sha256,
            'bytes_sha256' => hash('sha256', app(FileBytes::class)->get($file->storage_key))];
    }
    if ($input['action'] === 'expire') {
        PreparedAttachment::query()->where('operation_id', $input['p'])->update(['expires_at' => now()->subSecond()]);
    }
    if ($input['action'] === 'missing') {
        File::query()->whereKey($input['file'])->delete();
    }
    if ($input['action'] === 'stale_receipt_version') {
        $receipt = PreparedAttachment::query()->where('operation_id', $input['p'])->firstOrFail();
        DB::table('att_prepared_attachment_files')->where('prepared_id', $receipt->id)->increment('expected_version_number');
    }
    if ($input['action'] === 'immutable_probe') {
        $denied = [];
        foreach (['sha256' => null, 'version_number' => 2] as $column => $value) {
            try {
                DB::transaction(fn () => File::query()->whereKey($input['file'])->update([$column => $value]));
                $denied[$column] = false;
            } catch (QueryException) {
                $denied[$column] = true;
            }
        }
        $file = File::query()->findOrFail($input['file']);

        return ['immutable_mutations_denied' => $denied, 'sha256' => $file->sha256, 'version_number' => $file->version_number,
            'bytes_sha256' => hash('sha256', app(FileBytes::class)->get($file->storage_key))];
    }
    $receipts = PreparedAttachment::query()->where('object_id', $input['verification'])->get();

    $result = ['receipts' => $receipts->map(fn ($r) => $r->attributesToArray()
        + ['versions' => $r->files()->orderBy('position')->pluck('file_version_id')->all()])->all(),
        'commands' => DB::table('att_wire_commands')->whereIn('operation_id', $receipts->pluck('operation_id'))->get()->toArray(),
        'bindings' => DB::table('att_bindings')->where('object_id', $input['verification'])->count()];
    if (($input['effects'] ?? false) === true) {
        $result['audit'] = (new class extends Model {})->setTable('carrier_audit')->newQuery()->whereNull('carrier_audit.school_id')->get()->toArray();
        $result['outbox'] = (new class extends Model {})->setTable('carrier_outbox')->newQuery()->where('origin_scope_type', 'platform')->whereNull('origin_scope_id')->get()->toArray();
        $result['jobs'] = DB::table('jobs')->get()->toArray();
    }

    return $result;
});
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login] + $result, JSON_THROW_ON_ERROR);
