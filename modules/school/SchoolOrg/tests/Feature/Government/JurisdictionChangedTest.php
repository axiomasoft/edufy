<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Government;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SchoolOrg\Application\Government\ApplyJurisdictionChanged;
use SchoolOrg\Contracts\SchoolMembershipData;
use SchoolOrg\Contracts\SchoolMembershipReader;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Contracts\SchoolPermissionReader;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;
use SchoolOrg\Infrastructure\SchoolMinistryDenormEloquentWriter;

/** Prepared Government delivery only; the existing writer and subscription configuration stay in place. */
final class JurisdictionChangedTest extends ServiceTestCase
{
    use RefreshDatabase;

    public function test_duplicate_delivery_claims_one_durable_receipt_and_executes_one_update(): void
    {
        $school = School::factory()->create(['name' => 'Existing school', 'settings' => ['keep' => ['value' => 7]]]);
        $other = School::factory()->create();
        $before = $school->fresh()->getRawOriginal();
        $otherBefore = $other->fresh()->getRawOriginal();
        $event = $this->event($school->id);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            self::assertSame('applied', $this->deliver($event));
            // Resolve a fresh consumer: custody lives in SQL, not in this PHP instance.
            self::assertSame('duplicate', $this->deliver($event));
            $updates = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'update "org_schools"'));
            self::assertCount(1, $updates);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        self::assertSame(1, $this->receipts($event));
        self::assertSame($event->payload['ministry_id'], $school->fresh()->ministry_id);
        self::assertSame(1, $school->fresh()->ministry_revision);
        self::assertSame($otherBefore, $other->fresh()->getRawOriginal());
        foreach (['ministry_id', 'ministry_revision', 'updated_at'] as $field) {
            unset($before[$field]);
        }
        self::assertSame($before, array_diff_key($school->fresh()->getRawOriginal(), array_flip(['ministry_id', 'ministry_revision', 'updated_at'])));
    }

    public function test_stale_and_equal_revisions_do_not_replace_the_current_jurisdiction(): void
    {
        $school = School::factory()->create();
        $newest = $this->event($school->id, ['revision' => 3]);
        self::assertSame('applied', $this->deliver($newest));
        self::assertSame('stale', $this->deliver($this->event($school->id, ['revision' => 1])));
        self::assertSame('stale', $this->deliver($this->event($school->id, ['revision' => 3])));
        self::assertSame($newest->payload['ministry_id'], $school->fresh()->ministry_id);
        self::assertSame(3, $school->fresh()->ministry_revision);
        self::assertSame(3, DB::table('carrier_inbox')->where('consumer_key', JurisdictionChangedConsumer::CONSUMER_KEY)->count());
        $next = $this->event($school->id, ['revision' => 4]);
        self::assertSame('applied', $this->deliver($next));
        self::assertSame($next->payload['ministry_id'], $school->fresh()->ministry_id);
    }

    public function test_failed_projection_rolls_back_its_update_and_inbox_claim_for_retry(): void
    {
        $school = School::factory()->create();
        $before = $school->fresh()->getRawOriginal();
        $event = $this->event($school->id);
        $writer = new class implements SchoolMinistryDenormWriter
        {
            public function applyJurisdiction(string $schoolId, string $ministryId, int $revision): bool
            {
                (new SchoolMinistryDenormEloquentWriter)->applyJurisdiction($schoolId, $ministryId, $revision);
                throw new RuntimeException('projection failed after update');
            }
        };
        $tenant = app(TenantContext::class);
        $consumer = new JurisdictionChangedConsumer(new InboxDeduplicator, new ApplyJurisdictionChanged($tenant, $writer), $tenant);
        try {
            $tenant->runFor(new TenantKey('school', $school->id), fn () => $consumer->handle($event));
            self::fail('Projection failure must propagate.');
        } catch (RuntimeException $error) {
            self::assertSame('projection failed after update', $error->getMessage());
        }
        self::assertSame(0, $this->receipts($event));
        self::assertSame($before, $school->fresh()->getRawOriginal());
        self::assertSame('applied', $this->deliver($event));
        self::assertSame('duplicate', $this->deliver($event));
    }

    public function test_outer_rollback_releases_custody_and_projection_together(): void
    {
        $school = School::factory()->create();
        $before = $school->fresh()->getRawOriginal();
        $event = $this->event($school->id);
        DB::beginTransaction();
        try {
            self::assertSame('applied', $this->deliver($event));
            self::assertSame(1, $this->receipts($event));
        } finally {
            DB::rollBack();
        }
        self::assertSame(0, $this->receipts($event));
        self::assertSame($before, $school->fresh()->getRawOriginal());
        self::assertSame('applied', $this->deliver($event));
    }

    #[DataProvider('invalidFacts')]
    public function test_malformed_facts_are_refused_before_inbox_custody(array $payload): void
    {
        $school = School::factory()->create();
        $before = $school->fresh()->getRawOriginal();
        $event = $this->event($school->id, $payload);
        try {
            $this->deliver($event);
            self::fail('Malformed jurisdiction facts must be refused.');
        } catch (LogicException) {
            self::assertSame(0, $this->receipts($event));
            self::assertSame($before, $school->fresh()->getRawOriginal());
        }
    }

    public static function invalidFacts(): array
    {
        return [
            'wrong school' => [['school_id' => '01920000-0000-7000-8000-0000000000ff']],
            'invalid ministry' => [['ministry_id' => 'invalid']],
            'null ministry' => [['ministry_id' => null]],
            'invalid history' => [['history_id' => 'invalid']],
            'null history' => [['history_id' => null]],
            'zero revision' => [['revision' => 0]],
            'negative revision' => [['revision' => -1]],
            'string revision' => [['revision' => '2']],
            'float revision' => [['revision' => 2.0]],
            'invalid date' => [['valid_from' => '2026-02-30']],
            'non date' => [['valid_from' => 'tomorrow']],
            'null date' => [['valid_from' => null]],
            'extra field' => [['unexpected' => true]],
        ];
    }

    public function test_missing_fields_invalid_event_ids_and_envelope_scope_are_refused(): void
    {
        $school = School::factory()->create();
        $valid = $this->event($school->id);
        $cases = [];
        foreach (array_keys($valid->payload) as $field) {
            $payload = $valid->payload;
            unset($payload[$field]);
            $cases[] = new EventEnvelopeData($valid->eventId, $valid->name, 1, $valid->occurredAt, $school->id, $valid->actor, $payload);
        }
        $cases[] = new EventEnvelopeData('invalid', $valid->name, 1, $valid->occurredAt, $school->id, $valid->actor, $valid->payload);
        $cases[] = new EventEnvelopeData($valid->eventId, $valid->name, 1, $valid->occurredAt, null, $valid->actor, $valid->payload);
        $cases[] = new EventEnvelopeData($valid->eventId, $valid->name, 1, $valid->occurredAt, (string) Str::uuid7(), $valid->actor, $valid->payload);
        foreach ($cases as $event) {
            try {
                app(TenantContext::class)->runFor(new TenantKey('school', $school->id),
                    fn () => app(JurisdictionChangedConsumer::class)->handle($event));
                self::fail('Invalid envelope or missing payload field must be refused.');
            } catch (LogicException) {
                self::assertSame(0, DB::table('carrier_inbox')->where('consumer_key', JurisdictionChangedConsumer::CONSUMER_KEY)->count());
            }
        }
    }

    public function test_missing_platform_and_other_school_contexts_cannot_apply_or_claim_an_event(): void
    {
        $school = School::factory()->create();
        $event = $this->event($school->id);
        $tenant = app(TenantContext::class);
        $consumer = app(JurisdictionChangedConsumer::class);
        $tenant->clear();
        $attempts = [
            fn () => $consumer->handle($event),
            fn () => $tenant->runFor(TenantKey::platform(), fn () => $consumer->handle($event)),
            fn () => $tenant->runFor(new TenantKey('school', (string) Str::uuid7()), fn () => $consumer->handle($event)),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
                self::fail('The delivery boundary must install the matching school context.');
            } catch (LogicException) {
                self::assertSame(0, $this->receipts($event));
                self::assertNull($school->fresh()->ministry_id);
            }
        }
        self::assertSame('applied', $this->deliver($event));
    }

    public function test_unknown_events_and_versions_are_ignored_without_claiming_custody(): void
    {
        $school = School::factory()->create();
        $consumer = app(JurisdictionChangedConsumer::class);
        self::assertSame('ignored', $consumer->handle($this->event($school->id, name: 'gov.staff.changed')));
        self::assertSame('ignored', $consumer->handle($this->event($school->id, version: 2)));
        self::assertSame(0, DB::table('carrier_inbox')->where('consumer_key', JurisdictionChangedConsumer::CONSUMER_KEY)->count());
    }

    public function test_jurisdiction_projection_does_not_grant_school_permissions(): void
    {
        $school = School::factory()->create();
        $event = $this->event($school->id);
        $actor = (string) Str::uuid7();
        app()->bindIf(SchoolMembershipReader::class, function (): SchoolMembershipReader {
            $memberships = $this->createStub(SchoolMembershipReader::class);
            $memberships->method('inSchool')->willReturn(new SchoolMembershipData(false, false, [], []));

            return $memberships;
        });
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($event, $actor): void {
            $permissions = app(SchoolPermissionReader::class);
            self::assertNull($permissions->roleFor($actor, 'app.contingent.vetting.review'));
            self::assertSame('applied', app(JurisdictionChangedConsumer::class)->handle($event));
            self::assertNull($permissions->roleFor($actor, 'app.contingent.vetting.review'));
        });
    }

    private function event(string $schoolId, array $payload = [], string $name = JurisdictionChangedConsumer::NAME, int $version = 1): EventEnvelopeData
    {
        return new EventEnvelopeData((string) Str::uuid7(), $name, $version, new DateTimeImmutable, $schoolId,
            ['type' => 'system', 'id' => null], array_replace([
                'school_id' => $schoolId, 'ministry_id' => (string) Str::uuid7(), 'history_id' => (string) Str::uuid7(),
                'revision' => 1, 'valid_from' => '2026-10-27',
            ], $payload));
    }

    private function deliver(EventEnvelopeData $event): string
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $event->schoolId),
            fn () => app(JurisdictionChangedConsumer::class)->handle($event));
    }

    private function receipts(EventEnvelopeData $event): int
    {
        return DB::table('carrier_inbox')->where('consumer_key', JurisdictionChangedConsumer::CONSUMER_KEY)->where('event_id', $event->eventId)->count();
    }
}
