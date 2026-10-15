<?php

declare(strict_types=1);

namespace Moderation\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\Identity\SchoolPermissionReader;
use Moderation\Application\Ports\School\PlatformBanStaffMembership;
use Moderation\Application\Ports\School\SchoolStaffDirectory;

/**
 * C5.1 helpers for moderation module tests: the K1 accepting stub (Identity owns the real function), scripted owner
 * doubles, Platform policy snapshot values and outbox assertions on the owner-local carrier_outbox.
 */
trait ModerationTestSupport
{
    protected ScriptedSchool $school;

    /** K1 stub that rejects the given accounts (not canonical any more). */
    protected function rejectCanonicalReferences(string ...$accounts): void
    {
        CanonicalReferenceDouble::reject(array_values($accounts));
    }

    protected function scriptOwners(): ScriptedSchool
    {
        $this->school = new ScriptedSchool(app(TenantContext::class));
        foreach ([SchoolStaffDirectory::class, PlatformBanStaffMembership::class, SchoolPermissionReader::class, PlatformModerationReader::class] as $port) {
            $this->app->instance($port, $this->school);
        }
        $this->app->instance(EntitlementPort::class, new class implements EntitlementPort
        {
            public function isAgentEnabled(string $schoolId, string $agentCode): bool
            {
                return false;
            }

            public function creditGrant(string $schoolId): ?string
            {
                return null;
            }
        });

        return $this->school;
    }

    /** @param array<string, mixed> $values */
    protected function policy(string $scopeType, ?string $scopeId, array $values = []): void
    {
        $this->inScope($scopeType, $scopeId, fn () => app(PolicySnapshot::class)->remember($scopeType, $scopeId, 1, $values + [
            'mod.held_queue_sla_hours' => 24,
            'mod.teacher_appeal_window_days' => 14,
            'mod.pending_snapshot_ttl_hours' => 72,
        ], [], 3600));
    }

    protected function inSchool(string $schoolId, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
    }

    protected function inPlatform(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }

    protected function inScope(string $scopeType, ?string $scopeId, callable $operation): mixed
    {
        return $scopeType === 'school' && $scopeId !== null ? $this->inSchool($scopeId, $operation) : $this->inPlatform($operation);
    }

    /** @return list<array<string, mixed>> payloads of the given event in the owner-local outbox */
    protected function outbox(string $name): array
    {
        return array_map(
            static fn (object $row): array => json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
            DB::select('SELECT payload FROM carrier_outbox WHERE name = ? ORDER BY occurred_at, id', [$name]),
        );
    }

    protected function uuid(): string
    {
        return (string) Str::uuid7();
    }
}
