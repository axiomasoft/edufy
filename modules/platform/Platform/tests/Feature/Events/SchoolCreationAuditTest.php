<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Events;

use DateTimeImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Platform\Infrastructure\Audit\AuditProjector;

final class SchoolCreationAuditTest extends ServiceTestCase
{
    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_platform_projects_a_school_creation_once_under_its_authenticated_scope(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $registry = app(EventRegistry::class);
        $name = 'schoolorg.school.creation_audited';
        $entry = $registry->definition($name, 1);
        self::assertSame([], $entry['emitters']);
        self::assertSame([AuditProjector::CONSUMER], $entry['subscribers']);
        self::assertFalse(class_exists($entry['class']));

        $school = (string) Str::uuid7();
        $tenant = app(TenantContext::class);
        $payload = ['action' => 'admin.school.create', 'audit_id' => 12, 'scope_type' => 'region', 'scope_id' => (string) Str::uuid7()];
        $event = new EventEnvelopeData((string) Str::uuid7(), $name, 1, new DateTimeImmutable, $school,
            ['type' => 'user', 'id' => (string) Str::uuid7()], $payload);
        $handler = $registry->subscriber(AuditProjector::CONSUMER);
        $scope = new TenantKey('school', $school);
        try {
            $tenant->runFor($scope, fn () => new class($tenant, $registry, $payload) extends DomainEvent
            {
                public static function name(): string
                {
                    return 'schoolorg.school.creation_audited';
                }
            });
            self::fail('Platform published an imported event.');
        } catch (LogicException $error) {
            self::assertStringContainsString('собственные события', $error->getMessage());
        }
        try {
            DB::select(Relay::APPEND_SQL, ['schoolorg', $event->eventId, $name, 1, '{platform.audit.project}',
                json_encode($payload, JSON_THROW_ON_ERROR), null, null, $event->occurredAt->format('c'), 'user', $event->actor['id'], $school, false]);
            self::fail('The Platform runtime was authorized to append a School event.');
        } catch (QueryException $error) {
            self::assertSame('42501', $error->errorInfo[0]);
        }
        $tenant->runFor($scope, fn () => $handler($event));
        $tenant->runFor($scope, fn () => $handler($event));
        $projection = DB::table('audit_projection')->sole();
        self::assertSame($event->eventId, $projection->event_id);
        self::assertSame('school', $projection->producer);
        self::assertSame($payload['action'], $projection->action);
        self::assertSame('region', $projection->scope_type);
        self::assertSame($payload['scope_id'], $projection->scope_id);
        self::assertEquals($payload, json_decode($projection->payload, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, (int) DB::table('audit_projection_cursor')->where('consumer_key', AuditProjector::CONSUMER)->value('revision'));

        foreach ([
            [new TenantKey('school', (string) Str::uuid7()), $event],
            [$scope, new EventEnvelopeData((string) Str::uuid7(), $name, 1, $event->occurredAt, $school, $event->actor, $payload + ['email' => 'unexpected'])],
            [$scope, new EventEnvelopeData((string) Str::uuid7(), $name, 2, $event->occurredAt, $school, $event->actor, $payload)],
            [$scope, new EventEnvelopeData((string) Str::uuid7(), $name, 1, $event->occurredAt, $school, ['type' => 'system', 'id' => null], $payload)],
        ] as [$context, $invalid]) {
            try {
                $tenant->runFor($context, fn () => $handler($invalid));
                self::fail('The projection accepted an invalid envelope or scope.');
            } catch (LogicException) {
                self::assertSame(1, DB::table('audit_projection')->count());
            }
        }
    }
}
