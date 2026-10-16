<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Server\WireKernel;
use Files\Application\Scans\ScanRecords;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$responses = [];
foreach ($input['calls'] ?? [] as $call) {
    if ($call['new_kernel'] ?? false) {
        app()->forgetInstance(WireKernel::class);
    }
    $response = app(WireKernel::class)->handle('POST', '/internal/v1/uploads/create', ['authorization' => 'Bearer '.$call['bearer']], json_encode([
        'operation_id' => $input['operation'], 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => null, 'scope' => ['type' => 'school', 'owner' => 'files', 'id' => $input['school'], 'purpose' => 'uploads.create'],
        'reason' => null, 'expected_revision' => null, 'payload' => $call['payload'],
    ], JSON_THROW_ON_ERROR));
    $responses[] = ['status' => $response->status, 'body' => $response->body];
}
if ($input['work_queue'] ?? false) {
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--queue' => 'files']);
}
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    return [
        'intents' => UploadIntent::query()->where('scope_id', $input['school'])->orderBy('id')->get()->map(fn (UploadIntent $u): array => [
            'id' => $u->id, 'caller' => $u->caller_service, 'operation' => $u->operation_id,
            'sha256' => $u->sha256, 'expires_at' => $u->expires_at->toIso8601String(),
        ])->all(),
        'files' => File::query()->get()->map(fn (File $f): array => [
            'id' => $f->id, 'sha256' => $f->sha256, 'scan' => $f->scan_status->value,
            'verdict' => app(ScanRecords::class)->current($f->id)?->verdict,
        ])->all(),
        'jobs' => DB::table('jobs')->where('queue', 'files')->get(['id', 'queue', 'payload'])->map(fn ($job): array => [
            'id' => $job->id, 'queue' => $job->queue,
            'command' => json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR)['data']['command'],
        ])->all(),
    ];
});
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login, 'pid' => getmypid(), 'responses' => $responses] + $result, JSON_THROW_ON_ERROR);
