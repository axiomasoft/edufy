<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Domain\Models\Report;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('moderation');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    $rows = PrescreenVerdict::query()->where('owner', 'community')->where('content_hash', $input['content_hash']);
    $row = (clone $rows)->first();
    if ($row === null) {
        return ['verdicts' => 0, 'held' => 0];
    }
    if (($input['action'] ?? null) === 'revoke') {
        $row->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revision' => $row->revision + 1,
            'revoke_reason' => 'SYNTHETIC-TEST-REVOCATION'])->save();
    }

    $held = HeldContent::query()->where('request_id', $row->id)->first();

    return ['verdicts' => (clone $rows)->count(), 'reports' => Report::query()->when(isset($input['report_id']),
        fn ($query) => $query->whereKey($input['report_id']))->count(),
        'id' => $row->id, 'held' => HeldContent::query()->where('request_id', $row->id)->count(),
        'held_minor_surface' => $held?->minor_surface,
        'alerts' => $held === null ? 0 : DB::table('carrier_outbox')->where('name', 'moderation.provider.unconfigured')
            ->where('payload->held_id', $held->id)->count(),
        'verdict' => $row->verdict, 'preparation' => $row->preparation,
        'status_view' => app(PrescreenDecisions::class)->status($row->id),
        'binding' => $row->request_binding];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
