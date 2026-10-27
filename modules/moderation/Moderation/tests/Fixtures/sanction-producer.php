<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Tools\Testing\SanctionTransportFixture;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\School\PlatformBanStaffMembership;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Application\Processes\AppealProcess;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ScriptedSchool;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('moderation');
require dirname(__DIR__, 5).'/tools/testing/SanctionTransportFixture.php';
require_once dirname(__DIR__).'/Support/ScriptedSchool.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$actor = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
$reviewer = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[1];
// Isolate the prepared event path from legacy synchronous membership commands.
// These authority/membership collaborators are explicit doubles, not part of this wire proof.
$school = new ScriptedSchool(app(TenantContext::class));
if ($input['school'] !== null) {
    $school->addReviewer($input['school'], $actor);
    $school->addReviewer($input['school'], $reviewer);
}
$school->platformModerators = [$actor, $reviewer];
foreach ([PlatformBanStaffMembership::class, SchoolPermissionReader::class, PlatformModerationReader::class] as $port) {
    app()->instance($port, $school);
}
$productionSubscribers = app(EventRegistry::class)->definition('moderation.sanction.issued', 2)['subscribers'];
if (! ($input['production_registry'] ?? false)) {
    SanctionTransportFixture::install();
}
$result = app(TenantContext::class)->runFor($input['school'] === null ? TenantKey::platform() : new TenantKey('school', $input['school']),
    function () use ($input, $actor, $reviewer): array {
        if ($input['operation'] === 'issue') {
            $report = Report::factory()->create(['school_id' => $input['school'], 'reportable_id' => $input['user'],
                'status' => 'resolved', 'resolution' => 'sanction']);
            $id = app(SanctionProcess::class)->issue(['school_id' => $input['school'], 'user_id' => $input['user'],
                'report_id' => $report->id, 'kind' => $input['school'] === null ? 'platform_ban' : 'teaching_suspension',
                ...(($input['expiring'] ?? false) ? ['ends_at' => now('UTC')->subMinute()] : [])], $actor);
            $name = 'moderation.sanction.issued';
            $version = 2;
        } elseif ($input['operation'] === 'revoke') {
            $id = $input['sanction'];
            app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $actor);
            $name = 'moderation.sanction.revoked';
            $version = 1;
        } elseif ($input['operation'] === 'expire') {
            $id = $input['sanction'];
            app(SanctionProcess::class)->fire('sanctions.expire', $id, [], null);
            $name = 'moderation.sanction.expired';
            $version = 1;
        } elseif ($input['operation'] === 'appeal') {
            $id = $input['sanction'];
            // Explicit owner-local policy fixture, loaded before the appeal's transaction (no Platform IO).
            app(PolicySnapshot::class)->remember($input['school'] === null ? 'platform' : 'school',
                $input['school'], 1, ['mod.teacher_appeal_window_days' => 14], [], 3600);
            $appeals = app(AppealProcess::class);
            $appeal = $appeals->submit(['sanction_id' => $id, 'school_id' => $input['school'], 'reason' => 'test appeal'], $input['user']);
            $appeals->fire('sanctions.appeal_take_in_review', $appeal, [], $reviewer);
            $appeals->fire('sanctions.appeal_overturn', $appeal, [], $reviewer);
            $name = 'moderation.appeal.resolved';
            $version = 2;
        } else {
            throw new LogicException('Unknown sanction producer fixture operation.');
        }
        $row = DB::table('carrier_outbox')->where('name', $name)->where('schema_version', $version)->where('payload->sanction_id', $id)->sole();
        $published = app(Relay::class)->publishPending();
        $owner = Sanction::query()->findOrFail($id);

        return ['sanction' => $id, 'event_id' => $row->id, 'payload' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR),
            'revision' => $owner->revision, 'status' => $owner->status->value,
            'aggregate_id' => $row->aggregate_id, 'aggregate_revision' => (int) $row->aggregate_revision,
            'published' => $published, 'relayed' => DB::table('carrier_outbox')->where('id', $row->id)->value('relayed_at') !== null];
    });
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login,
    'production_subscribers' => $productionSubscribers,
    'foreign_consumer_loaded' => class_exists('Contingent\\Infrastructure\\Messaging\\SanctionEventsConsumer'),
    'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
