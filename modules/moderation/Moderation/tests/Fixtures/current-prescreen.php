<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Domain\Models\PrescreenVerdict;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('moderation');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor($input['school'] === null ? TenantKey::platform() : new TenantKey('school', $input['school']), function () use ($input): array {
    $owner = app(PrescreenDecisions::class);
    $verdict = PrescreenVerdict::query()->findOrFail($input['prescreen']);
    if ($input['action'] === 'complete') {
        // Explicit trusted human-completion fixture, not moderator-policy admission.
        $owner->completeHeld($verdict->held_id, true, $input['actor']);
    } elseif ($input['action'] === 'revoke') {
        $owner->revoke($verdict->id, $input['actor'], null, 'I24 explicit owner fixture');
    } elseif ($input['action'] === 'noncurrent_policy') {
        // A valid, noncurrent policy row is a negative fixture, never a policy producer.
        $copy = $verdict->replicate();
        $copy->policy_version = PrescreenDecisions::POLICY_VERSION + 1;
        $copy->save();
        $verdict = $copy;
    } elseif ($input['action'] === 'supersede') {
        // Only the generic Moderation protocol is exercised; Messenger has no edit producer.
        $owner->request('community', ['owner' => 'community', 'object_type' => $verdict->object_type,
            'object_id' => $verdict->object_id, 'object_revision' => $verdict->object_revision + 1,
            'content_hash' => hash('sha256', $input['body']), 'snapshot' => ['body' => $input['body']],
            'age_band' => 'unknown', 'surface' => 'school_messenger', 'minor_surface' => true, 'school_id' => $input['school']]);
    }

    return ['view' => $owner->status($verdict->id), 'object_id' => $verdict->object_id, 'owner' => $verdict->owner,
        'content_hash' => $verdict->content_hash, 'request_binding' => $verdict->request_binding,
        'current_policy' => PrescreenDecisions::POLICY_VERSION,
        'same_object_rows' => PrescreenVerdict::query()->where('owner', $verdict->owner)
            ->where('object_type', $verdict->object_type)->where('object_id', $verdict->object_id)->count()];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login,
    'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
