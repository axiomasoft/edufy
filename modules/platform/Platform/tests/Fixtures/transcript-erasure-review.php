<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ErasureRequest;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('platform');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor($input['school'] === null ? TenantKey::platform() : new TenantKey('school', $input['school']), function () use ($input): array {
    if (($input['action'] ?? null) === 'cleanup') {
        ErasureRequest::query()->whereKey($input['id'])->where('subject_user_id', $input['student'])
            ->where('purpose', 'synthetic_transcript_review')->where('status', 'received')->delete();

        return ['cleaned' => true];
    }
    // A pending synthetic review fact. No erasure transition, deletion or cleanup authorization is issued.
    $request = ErasureRequest::factory()->create(['school_id' => $input['school'], 'subject_user_id' => $input['student'],
        'requested_by' => $input['student'], 'purpose' => 'synthetic_transcript_review', 'scope' => [], 'required_owners' => [], 'version' => 1]);

    return ['id' => $request->id, 'login' => DB::selectOne('SELECT session_user AS login')->login];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
