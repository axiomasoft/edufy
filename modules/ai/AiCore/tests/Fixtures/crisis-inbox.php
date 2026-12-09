<?php

declare(strict_types=1);

use AiCore\Application\Crisis\ApplyCrisisInboxReceipt;
use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Contracts\CrisisReportData;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
require dirname(__DIR__).'/Support/AiPolicy.php';
OwnerApplications::boot('ai');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$scope = new TenantKey('school', $input['school']);
$tenant = app(TenantContext::class);
$relay = app(Relay::class);

if ($input['action'] === 'report') {
    AiPolicy::forPlatform();
    AiPolicy::forSchool($input['school']);
    $id = $tenant->runFor($scope, fn () => app(ReportCrisisEvent::class)->execute(new CrisisReportData(
        studentId: $input['student'], schoolId: $input['school'], triggerSource: 'synthetic_test',
        category: 'self_harm', actionTaken: 'notify_staff', sourceType: 'synthetic', sourceRef: 'commerce-outage',
    )));
    $result = ['published' => $relay->publishPending()];
} elseif ($input['action'] === 'receive') {
    $result = ['processed' => $relay->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20)];
    $id = $input['crisis'];
} else {
    throw new RuntimeException('Unknown AiCore crisis fixture action.');
}

$crisis = $tenant->runFor($scope, fn () => AiCrisisEvent::query()->findOrFail($id));
echo json_encode($result + [
    'crisis' => $id,
    'source_event_id' => $crisis->notification_source_event_id,
    'receipt_event_id' => $crisis->notification_receipt_event_id,
    'parent_notified' => $crisis->parent_notified_at !== null,
], JSON_THROW_ON_ERROR);
