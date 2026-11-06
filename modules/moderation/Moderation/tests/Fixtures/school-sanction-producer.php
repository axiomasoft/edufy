<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Tools\Testing\SanctionTransportFixture;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('moderation');
require dirname(__DIR__, 5).'/tools/testing/SanctionTransportFixture.php';
// Delivery overlay only. School permission/staff and Platform authority ports are not replaced.
SanctionTransportFixture::install();
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    try {
        if ($input['operation'] === 'issue') {
            $report = Report::factory()->create(['school_id' => $input['school'], 'reportable_id' => $input['user'],
                'status' => 'resolved', 'resolution' => 'sanction']);
            $id = app(SanctionProcess::class)->issue(['school_id' => $input['school'], 'user_id' => $input['user'],
                'report_id' => $report->id, 'kind' => 'teaching_suspension'], $input['actor']);
            $name = 'moderation.sanction.issued';
            $version = 2;
        } else {
            $id = $input['sanction'];
            app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $input['actor']);
            $name = 'moderation.sanction.revoked';
            $version = 1;
        }
    } catch (CapabilityUnavailable|LogicException $error) {
        return ['rejected' => true, 'reason' => $error instanceof CapabilityUnavailable ? $error->reason : 'policy_denied',
            'revision' => isset($input['sanction']) ? Sanction::query()->findOrFail($input['sanction'])->revision : null];
    }
    $event = DB::table('carrier_outbox')->where('name', $name)->where('schema_version', $version)->where('payload->sanction_id', $id)->sole();
    app(Relay::class)->publishPending();
    $sanction = Sanction::query()->findOrFail($id);

    return ['rejected' => false, 'sanction' => $id, 'event_id' => $event->id, 'revision' => $sanction->revision,
        'status' => $sanction->status->value, 'payload' => json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR)];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login,
    'transaction_level' => DB::transactionLevel(), 'authority' => 'actual School HTTP; seeded membership and trusted actor fixture'], JSON_THROW_ON_ERROR);
