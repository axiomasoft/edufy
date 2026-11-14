<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Prescreen\VerdictMapper;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Application\Queue\PendingSnapshotReadDetector;
use Moderation\Application\Queue\ReadPendingSnapshot;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\Report;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * the Identity privacy-review authority is a scripted owner double (platform moderator vs school admin); read
 * events are asserted in the owner-local carrier_audit written by AuditPort instead of Platform audit_log; the
 * detector reads the same local feed. Settings come from the local policy snapshot. Assertions kept.
 */
final class PendingSnapshotAccessTest extends TestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private string $schoolA;

    private string $platformReviewer;

    private string $reviewer;

    private function privacyFixtures(): void
    {
        $this->scriptOwners();
        $this->schoolA = $this->uuid();
        $this->platformReviewer = $this->uuid();
        $this->reviewer = $this->uuid();
        $this->school->addStaff($this->schoolA, $this->uuid())->addReviewer($this->schoolA, $this->reviewer);
        $this->policy('school', $this->schoolA);
        $this->policy('platform', null);
        $this->app->instance(PrivacyReviewAuthority::class, new class($this->platformReviewer) implements PrivacyReviewAuthority
        {
            public function __construct(private string $platformReviewer) {}

            public function authorize(string $actorId, bool $platformOnly = false): string
            {
                if ($actorId !== $this->platformReviewer) {
                    throw new AuthorizationException('Privacy review requires the platform contour.');
                }

                return 'platform_moderator';
            }
        });
    }

    /** @return list<AuditRecord> read events of school A in the owner-local audit feed */
    private function readEvents(): array
    {
        return array_map(static fn (array $entry): AuditRecord => $entry['record'],
            $this->inSchool($this->schoolA, fn (): array => app(AuditReadFeed::class)->forAction(ReadPendingSnapshot::ACTION)));
    }

    public function test_platform_reader_case_ttl_boundary_and_durable_historical_read(): void
    {
        $this->privacyFixtures();
        $tenant = app(TenantContext::class);
        [$case, $snapshot] = $this->snapshot();
        $read = fn () => $tenant->runFor(TenantKey::platform(), fn () => app(ReadPendingSnapshot::class)->execute($snapshot->id, $case->id, $this->platformReviewer, $this->schoolA));
        $this->travelTo(now()->microsecond(123456));
        self::assertSame('private original', $read());
        $this->travelTo($case->created_at->addHours(72)->subSecond());
        self::assertSame('private original', $read());
        $this->travelTo($case->created_at->addHours(72));
        self::assertSame('private original', $read());
        $events = $this->readEvents();
        self::assertCount(3, $events);
        self::assertSame('read', $events[0]->accessKind);
        self::assertSame($snapshot->id, $events[0]->objectId);
        self::assertStringNotContainsString('private original', json_encode($events, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('original_body', $snapshot->toArray());
        self::assertArrayNotHasKey('body', $snapshot->toArray());
        $this->travel(1)->seconds();
        $this->denied($read); // fresh snapshot cannot reset case age
        $this->closeCase($case->id, 'sanctions.resolve_no_sanction');
        self::assertSame([], $tenant->runFor(TenantKey::platform(), fn () => app(PendingSnapshotReadDetector::class)->violations($this->platformReviewer, $this->schoolA)));
        $this->denied($read);
        $mapped = app(VerdictMapper::class)->mapSync(['verdict' => 'allow', 'content_out' => 'redacted'], 'private original');
        self::assertArrayNotHasKey('original_body', $mapped);
        self::assertSame('redacted', $mapped['published_body'] ?? null);
    }

    public function test_school_role_wrong_case_closed_case_and_audit_failure_never_return_bytes(): void
    {
        $this->privacyFixtures();
        [$case, $snapshot] = $this->snapshot();
        $tenant = app(TenantContext::class);
        $this->denied(fn () => $tenant->runFor(new TenantKey('school', $this->schoolA), fn () => app(ReadPendingSnapshot::class)->execute($snapshot->id, $case->id, $this->reviewer, $this->schoolA)));
        $other = $tenant->runFor(new TenantKey('school', $this->schoolA), fn () => Report::factory()->create(['school_id' => $this->schoolA]));
        $this->denied(fn () => $tenant->runFor(TenantKey::platform(), fn () => app(ReadPendingSnapshot::class)->execute($snapshot->id, $other->id, $this->platformReviewer, $this->schoolA)));
        [$platformCase, $platformSnapshot] = $tenant->runFor(TenantKey::platform(), function (): array {
            $report = Report::factory()->create(['school_id' => null, 'reportable_id' => null, 'reportable_ref' => 'platform-content']);
            $held = HeldContent::query()->create(['school_id' => null, 'surface' => 'platform', 'content_ref' => 'platform-content',
                'body' => 'redacted', 'original_body' => 'platform original', 'request_id' => 'platform-p57',
                'case_id' => $report->id, 'status' => 'held', 'minor_surface' => true]);

            return [$report, $held];
        });
        $this->denied(fn () => $tenant->runFor(TenantKey::platform(), fn () => app(ReadPendingSnapshot::class)->execute(
            $platformSnapshot->id, $platformCase->id, $this->platformReviewer, $this->schoolA)));
        $read = fn () => $tenant->runFor(TenantKey::platform(), fn () => app(ReadPendingSnapshot::class)->execute($snapshot->id, $case->id, $this->platformReviewer, $this->schoolA));
        DB::beginTransaction();
        try {
            $read();
            self::fail('Outer transaction permitted non-durable read');
        } catch (\LogicException $e) {
            self::assertStringContainsString('durable audit', $e->getMessage());
        } finally {
            DB::rollBack();
        }
        // Real database insert failure, not a fake successful audit.
        DB::statement("ALTER TABLE carrier_audit ADD CONSTRAINT p57_audit_failure CHECK (action <> 'moderation.pending_snapshot.read')");
        try {
            $read();
            self::fail('Failed audit returned raw content');
        } catch (QueryException) {
            self::assertSame([], $this->readEvents());
        } finally {
            DB::statement('ALTER TABLE carrier_audit DROP CONSTRAINT p57_audit_failure');
        }
        $this->closeCase($case->id, 'sanctions.dismiss');
        $this->denied($read);
    }

    public function test_detector_returns_actual_invalid_event_ids(): void
    {
        $this->privacyFixtures();
        [$case, $snapshot] = $this->snapshot();
        $tenant = app(TenantContext::class);
        $ids = $tenant->runFor(new TenantKey('school', $this->schoolA), function () use ($case, $snapshot): array {
            $ids = [];
            foreach (['school-role', 'expired', 'closed', 'wrong-case'] as $violation) {
                $payload = ['case_id' => $case->id, 'snapshot_id' => $snapshot->id, 'case_opened_at' => $case->created_at->toAtomString(),
                    'read_at' => ($violation === 'expired' ? $case->created_at->addHours(73) : now())->toAtomString(),
                    'case_status' => $violation === 'closed' ? 'resolved' : 'open', 'contour' => 'platform', 'ttl_hours' => 72];
                $ids[] = app(AuditPort::class)->write(new AuditRecord(action: ReadPendingSnapshot::ACTION,
                    actorId: $this->platformReviewer, actorRole: $violation === 'school-role' ? 'school_admin' : 'platform_moderator',
                    panel: 'platform', schoolId: $this->schoolA, accessKind: 'read', objectType: 'mod_held_content', objectId: $snapshot->id,
                    scopeType: 'moderation_case', scopeId: $violation === 'wrong-case' ? $snapshot->id : $case->id, payload: $payload))->id;
            }

            return $ids;
        });
        $actual = $tenant->runFor(TenantKey::platform(), fn () => app(PendingSnapshotReadDetector::class)->violations($this->platformReviewer, $this->schoolA));
        self::assertEqualsCanonicalizing($ids, array_map(fn ($key) => $key->id, $actual));
    }

    public function test_detector_preserves_event_order_across_batches_and_postgres_uuid_spellings(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->privacyFixtures();
        [$case, $snapshot] = $this->snapshot();
        $entries = [];
        $scopes = array_map(fn () => $this->uuid(), range(1, 500));
        array_push($scopes, $case->id, strtoupper($case->id), '{'.str_replace('-', '', $case->id).'}');
        foreach ($scopes as $i => $scope) {
            $entries[] = ['key' => new AuditKey($i + 1, now()->toDateTimeImmutable()),
                'record' => new AuditRecord(action: ReadPendingSnapshot::ACTION, actorId: $this->platformReviewer,
                    actorRole: 'platform_moderator', panel: 'platform', schoolId: $this->schoolA, accessKind: 'read',
                    objectType: 'mod_held_content', objectId: strtoupper($snapshot->id), scopeType: 'moderation_case', scopeId: $scope,
                    payload: ['case_id' => $case->id, 'snapshot_id' => $snapshot->id, 'case_opened_at' => $case->created_at->toAtomString(),
                        'read_at' => now()->toAtomString(), 'case_status' => 'open', 'contour' => 'platform', 'ttl_hours' => 72],
                    createdAt: now()->toDateTimeImmutable())];
        }
        app()->instance(AuditReadFeed::class, new class($entries) implements AuditReadFeed
        {
            public function __construct(private array $entries) {}

            public function forAction(string $action): array
            {
                return $this->entries;
            }
        });
        $actual = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(PendingSnapshotReadDetector::class)
            ->violations($this->platformReviewer, $this->schoolA));
        self::assertSame(range(1, 500), array_map(fn ($key) => $key->id, $actual));
    }

    public function test_detector_still_rejects_invalid_uuid_in_sql(): void
    {
        $this->privacyFixtures();
        app()->instance(AuditReadFeed::class, new class implements AuditReadFeed
        {
            public function forAction(string $action): array
            {
                return [['key' => new AuditKey(1, new \DateTimeImmutable),
                    'record' => new AuditRecord(action: $action, objectId: null, scopeId: 'invalid-uuid')]];
            }
        });
        $this->expectException(QueryException::class);
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(PendingSnapshotReadDetector::class)
            ->violations($this->platformReviewer, $this->schoolA));
    }

    /** @return array{Report, HeldContent} */
    private function snapshot(): array
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function (): array {
            $case = Report::factory()->create(['school_id' => $this->schoolA, 'reportable_id' => null, 'reportable_ref' => 'pending-post', 'created_at' => now()->subHour()]);
            $snapshot = HeldContent::query()->create(['school_id' => $this->schoolA, 'surface' => 'school_community',
                'content_ref' => 'pending-post', 'body' => 'redacted', 'original_body' => 'private original',
                'request_id' => 'p57-raw', 'case_id' => $case->id, 'status' => 'held', 'minor_surface' => true]);

            return [$case, $snapshot];
        });
    }

    private function closeCase(string $caseId, string $edge): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function () use ($caseId, $edge): void {
            $process = app(ComplaintProcess::class);
            $process->fire('sanctions.take_in_review', $caseId, [], $this->reviewer);
            $process->fire($edge, $caseId, [], $this->reviewer);
        });
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('Unauthorized snapshot read succeeded');
        } catch (AuthorizationException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }
}
