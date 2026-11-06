<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'family') {
    // Owning fixture only: a legal-representative link is not a personal-data consent grant.
    $parent = User::factory()->create();
    $student = User::query()->findOrFail($input['student']);
    ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $student->id, 'consent_given' => false, 'consent_at' => null]);
    $proofs = [];
    foreach (['parent' => $parent, 'student' => $student] as $role => $user) {
        $session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);
        $proofs[$role] = ['id' => $user->id, 'credential' => app(ExchangeActorCredential::class)->execute($session, 'community')['actor_credential']];
    }
    $result = $proofs;
} elseif ($input['action'] === 'inspect') {
    $result = app(TenantContext::class)->runFor(new TenantKey($input['school'] === null ? 'platform' : 'school', $input['school']), function () use ($input): array {
        $rows = Consent::query()->where('student_id', $input['student'])->orderBy('id')->get();

        return ['rows' => $rows->map(fn (Consent $row): array => ['id' => $row->id, 'granted' => $row->granted,
            'hash' => hash('sha256', json_encode($row->getAttributes(), JSON_THROW_ON_ERROR))])->all()];
    });
} else {
    throw new RuntimeException('Unknown consent owner fixture action. Mutations use identity.consent.grant/revoke HTTP.');
}
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
