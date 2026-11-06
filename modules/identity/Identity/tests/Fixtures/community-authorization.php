<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'remove_guardian') {
    ParentLink::query()->where('parent_id', $input['parent'])->where('student_id', $input['student'])->delete();
    $result = ['removed' => true];
} else {
    $result = [];
    foreach (['teacher', 'student', 'parent', 'outsider'] as $role) {
        $user = User::factory()->create(['birth_date' => now()->subYears($role === 'student' ? 12 : 40)->toDateString()]);
        $session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);
        $proof = app(ExchangeActorCredential::class)->execute($session, 'community');
        $result[$role] = ['id' => $user->id, 'credential' => $proof['actor_credential']];
    }
    ParentLink::factory()->create(['parent_id' => $result['parent']['id'], 'student_id' => $result['student']['id'],
        'consent_given' => true, 'consent_at' => now()]);
}
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
