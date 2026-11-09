<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Messenger\Application\Gate\GateConnectionContext;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Policies\PlatformPolicyCatalog;
use Messenger\Contracts\GateDenyCode;
use Messenger\Database\Seeders\MessengerPolicySeeder;
use Messenger\Domain\Models\MessagePolicy;

require_once __DIR__.'/support.php';

describe('Deny by default messenger policies', function (): void {
    it('keeps access closed when any platform seed row is removed', function (string $actorRole, string $targetRole): void {
        messengerSeedPolicies();

        messengerRunPlatform(function () use ($actorRole, $targetRole): void {
            MessagePolicy::query()
                ->whereNull('school_id')
                ->where('actor_role', $actorRole)
                ->where('target_role', $targetRole)
                ->delete();

            $decision = app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
                actorUserId: User::factory()->create()->id,
                actorRole: $actorRole,
                targetUserId: User::factory()->create()->id,
                targetRole: $targetRole,
                schoolId: null,
                classId: $targetRole === 'student' ? (string) Str::uuid7() : null,
                clubId: $actorRole === 'club_leader' ? (string) Str::uuid7() : null,
            ));

            expect($decision->allowed)->toBeFalse();
        });
    })->with(function (): array {
        $cases = [];

        foreach (PlatformPolicyCatalog::rows() as $row) {
            if ($row['permission']->value === 'allowed' || $row['permission']->value === 'own_class_only' || $row['permission']->value === 'own_club_only') {
                $cases["{$row['actor_role']} -> {$row['target_role']}"] = [$row['actor_role'], $row['target_role']];
            }
        }

        return $cases;
    });

    it('seeds platform policies idempotently', function (): void {
        messengerRunPlatform(function (): void {
            (new MessengerPolicySeeder)->run();
            $firstCount = MessagePolicy::query()->whereNull('school_id')->count();

            (new MessengerPolicySeeder)->run();

            expect(MessagePolicy::query()->whereNull('school_id')->count())->toBe($firstCount);
        });
    });

    it('returns policy_missing for unknown pairs after seeding', function (): void {
        messengerSeedPolicies();

        $decision = messengerRunPlatform(fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: User::factory()->create()->id,
            actorRole: 'club_leader',
            targetUserId: User::factory()->create()->id,
            targetRole: 'methodist',
            schoolId: null,
        )));

        expect($decision->denyCode)->toBe(GateDenyCode::PolicyMissing);
    });

    it('detects no direct MessengerPort usage outside the gate layer', function (): void {
        $command = 'grep -rn "MessengerPort\\|Chatom" Modules --include="*.php"'
            .' | grep -v "modules/community/Messenger/src/\\(Contracts\\|Infrastructure\\|Application/Gate\\)"'
            .' | grep -v "modules/community/Messenger/config/"'
            .' | grep -v "modules/identity/Identity/src/Domain/Models/User.php"'
            .' | grep -v "modules/ai/AiCore/src/Domain/Enums/CrisisSourceType.php"'
            .' | grep -v "modules/moderation/Moderation/src/Application/Crisis/CrisisSourceResolver.php"'
            .' | grep -v "modules/platform/Platform/src/Application/Registry/ModuleTreeConsistency.php"'
            .' | grep -v "database/migrations" | wc -l';
        $count = (int) trim((string) shell_exec($command));

        expect($count)->toBe(0);
    });
});
