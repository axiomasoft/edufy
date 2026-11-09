<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Prescreen\HeldWithoutCase;
use Moderation\Contracts\PrescreenGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pure admission negatives: no SQL, HTTP or provider/policy qualification. */
final class CurrentPrescreenVerdictTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    #[DataProvider('invalidBindings')]
    public function test_invalid_current_verdict_binding_is_rejected_before_sql_or_provider_io(array $changes, string $reason, string $pointer): void
    {
        $owner = $this->owner();
        $request = array_replace([
            'owner' => 'community', 'object_type' => 'message', 'object_id' => 'immutable-proposal', 'object_revision' => 1,
            'content_hash' => hash('sha256', 'body'), 'snapshot' => ['body' => 'body'],
            'school_id' => self::SCHOOL, 'age_band' => 'unknown', 'surface' => 'school_messenger', 'minor_surface' => true,
        ], $changes);
        try {
            $owner->authorizationBinding('community', $request);
            self::fail('An invalid binding must be refused before reading or preparing a verdict.');
        } catch (BoundaryRejected $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame($pointer, $error->pointer);
        }
    }

    public static function invalidBindings(): array
    {
        return [
            'foreign owner' => [['owner' => 'marketplace'], BoundaryRejected::FORBIDDEN, '/payload/owner'],
            'noncurrent expected policy' => [['policy_version' => PrescreenDecisions::POLICY_VERSION + 1], BoundaryRejected::STALE, '/payload/policy_version'],
            'untyped expected policy' => [['policy_version' => (string) PrescreenDecisions::POLICY_VERSION], BoundaryRejected::STALE, '/payload/policy_version'],
            'foreign school' => [['school_id' => '01920000-0000-7000-8000-0000000000a2'], BoundaryRejected::FORBIDDEN, '/payload/school_id'],
            'changed content hash' => [['content_hash' => hash('sha256', 'other')], BoundaryRejected::INVALID, '/payload/content_hash'],
            'ambiguous source' => [['files_ref' => ['file_id' => self::SCHOOL, 'version' => 1]], BoundaryRejected::INVALID, '/payload'],
            'missing source' => [['snapshot' => null], BoundaryRejected::INVALID, '/payload'],
        ];
    }

    #[DataProvider('transactionDepths')]
    public function test_ambient_transaction_cannot_start_current_verdict_preparation(int $depth): void
    {
        $previous = DB::getFacadeRoot();
        $connection = new class($depth)
        {
            public function __construct(private int $depth) {}

            public function connection(): self
            {
                return $this;
            }

            public function transactionLevel(): int
            {
                return $this->depth;
            }

            public function getConnections(): array
            {
                return [];
            }
        };
        DB::swap($connection);
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Prescreen owner IO requires no caller transaction.');
            $this->owner()->prepare('community', []);
        } finally {
            $previous === null ? DB::clearResolvedInstance('db') : DB::swap($previous);
        }
    }

    public static function transactionDepths(): array
    {
        return ['transaction' => [1], 'savepoint' => [2]];
    }

    private function owner(): PrescreenDecisions
    {
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('key')->willReturn(new TenantKey('school', self::SCHOOL));
        $gate = $this->createMock(PrescreenGate::class);
        $gate->expects(self::never())->method('screen');

        return new PrescreenDecisions($gate, new HeldWithoutCase,
            $this->createStub(EventBus::class), $this->createStub(EventRegistry::class), $tenant, $this->createStub(AuditPort::class));
    }
}
