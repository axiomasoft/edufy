<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Processes\SchoolSanctionAdmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Invocation admission only; actual membership writes remain School-owned. */
final class SanctionMembershipEffectTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    private const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    #[DataProvider('invalidAdmissions')]
    public function test_invalid_admission_cannot_reach_a_membership_effect(string $edge, array $payload, ?string $actor, int $depth, string $reason): void
    {
        $previous = DB::getFacadeRoot();
        $database = new class($depth)
        {
            public function __construct(private int $depth) {}

            public function transactionLevel(): int
            {
                return $this->depth;
            }

            public function getConnections(): array
            {
                return [];
            }
        };
        DB::swap($database);
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('key')->willReturn(new TenantKey('school', self::SCHOOL));
        $called = false;
        try {
            (new SchoolSanctionAdmission($tenant))->execute($edge, 'mod_complaint', null, $payload, $actor,
                function () use (&$called): string {
                    $called = true;

                    return 'must-not-run';
                });
            self::fail('Invalid invocation must not reach the local operation.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame($reason, $error->reason);
            self::assertFalse($called);
        } finally {
            $previous === null ? DB::clearResolvedInstance('db') : DB::swap($previous);
        }
    }

    public static function invalidAdmissions(): array
    {
        $payload = ['school_id' => self::SCHOOL, 'reportable_type' => 'users', 'reportable_id' => self::ACTOR];

        return [
            'missing explicit school' => ['sanctions.report', [], self::ACTOR, 0, 'school_binding_required'],
            'wrong school' => ['sanctions.report', [...$payload, 'school_id' => '01920000-0000-7000-8000-0000000000a2'], self::ACTOR, 0, 'school_binding_changed'],
            'actor substitution' => ['sanctions.report', [...$payload, '_actor_id' => 'another-actor'], self::ACTOR, 0, 'actor_binding_changed'],
            'issuer substitution' => ['sanctions.report', [...$payload, 'issued_by' => 'another-actor'], self::ACTOR, 0, 'actor_binding_changed'],
            'nonstaff target type' => ['sanctions.report', [...$payload, 'reportable_type' => 'message'], self::ACTOR, 0, 'school_staff_target_required'],
            'missing reporter' => ['sanctions.report', $payload, null, 0, 'school_staff_target_required'],
            'system reporter' => ['sanctions.report', $payload, 'system', 0, 'school_staff_target_required'],
            'unknown operation' => ['sanctions.delete', $payload, self::ACTOR, 0, 'unsupported_operation'],
            'ambient transaction' => ['sanctions.report', $payload, self::ACTOR, 1, 'unexpected_transaction_or_nested_admission'],
            'nested transaction' => ['sanctions.report', $payload, self::ACTOR, 2, 'unexpected_transaction_or_nested_admission'],
        ];
    }
}
