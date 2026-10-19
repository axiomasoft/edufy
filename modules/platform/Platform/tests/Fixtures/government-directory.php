<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Domain\Models\LifecycleCommand;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('platform');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): void {
    $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
    $request = app(SubmitErasureRequest::class)->execute(subjectUserId: $accounts[0], requestedBy: $accounts[1]);
    // Each fixture acknowledgement is a new version of the same lifecycle request.
    if (LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'school')->where('version', $request->version)->whereNotNull('acknowledged_at')->exists()) {
        $request = app(LifecycleCoordinator::class)->advance($request->id);
    }
    $school = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'school')->where('version', $request->version)->sole();
    app(LifecycleCoordinator::class)->acknowledge(owner: 'school', commandId: $school->id, version: $request->version, disposition: 'retained', entryIds: $input['schools']);
});
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
