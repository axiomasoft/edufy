<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Moderation\Application\Processes\AppealProcess;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The owner facts School consumes, not a foreign membership writer. Authority/policy are explicit local fixtures. */
#[Group('k1-real')]
final class SanctionMembershipEffectTest extends ServiceTestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private string $schoolId;

    private string $teacher;

    private string $issuer;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        [$this->teacher, $this->issuer, $this->reviewer] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->schoolId = (string) Str::uuid7();
        $this->scriptOwners()->addStaff($this->schoolId, $this->teacher)->addReviewer($this->schoolId, $this->issuer);
        $this->school->platformModerators = [$this->reviewer];
        $this->policy('school', $this->schoolId);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    #[DataProvider('terminalOperations')]
    public function test_membership_source_facts_follow_persisted_issue_and_terminal_revision(string $operation, string $name, int $version, string $status): void
    {
        self::assertSame('moderation_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->inSchool($this->schoolId, function () use ($operation, $name, $version, $status): void {
            $id = $this->issue();
            $issued = $this->fact('moderation.sanction.issued', 2, $id);
            self::assertEquals(['sanction_id' => $id, 'user_id' => $this->teacher, 'school_id' => $this->schoolId,
                'scope' => 'school', 'kind' => 'teaching_suspension', 'sanction_status' => 'active', 'sanction_revision' => 1], $issued);
            self::assertTrue($this->school->active($this->schoolId, $this->teacher));
            if ($operation === 'appeal') {
                $appeals = app(AppealProcess::class);
                $appeal = $appeals->submit(['sanction_id' => $id, 'school_id' => $this->schoolId, 'reason' => 'explicit fixture'], $this->teacher);
                $appeals->fire('sanctions.appeal_take_in_review', $appeal, [], $this->reviewer);
                $terminal = fn () => $appeals->fire('sanctions.appeal_overturn', $appeal, [], $this->reviewer);
            } else {
                $terminal = fn () => app(SanctionProcess::class)->fire('sanctions.'.$operation, $id, [], $operation === 'expire' ? null : $this->issuer);
            }
            $terminal();
            $stored = Sanction::query()->findOrFail($id);
            $fact = $this->fact($name, $version, $id);
            self::assertSame([$status, 2], [$stored->status->value, $stored->revision]);
            self::assertSame([$id, $this->teacher, $this->schoolId, 'school', 'teaching_suspension', $status, 2],
                [$fact['sanction_id'], $fact['user_id'], $fact['school_id'], $fact['scope'], $fact['kind'], $fact['sanction_status'], $fact['sanction_revision']]);
            self::assertSame($issued, $this->fact('moderation.sanction.issued', 2, $id));
            $before = DB::table('carrier_outbox')->count();
            try {
                $terminal();
            } catch (LogicException) {
                // A repeated terminal edge may be refused; it must not emit another fact.
            }
            self::assertSame($before, DB::table('carrier_outbox')->count());
            self::assertTrue($this->school->active($this->schoolId, $this->teacher), 'Moderation must leave membership effects to School.');
        });
        app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()),
            fn () => self::assertSame(0, Sanction::query()->count()));
    }

    public static function terminalOperations(): array
    {
        return [
            'system expiry' => ['expire', 'moderation.sanction.expired', 1, 'expired'],
            'school revoke' => ['revoke', 'moderation.sanction.revoked', 1, 'revoked'],
            'independent appeal fixture' => ['appeal', 'moderation.appeal.resolved', 2, 'revoked'],
        ];
    }

    public function test_revoked_school_reviewer_cannot_emit_an_issued_membership_fact(): void
    {
        $this->school->reviewers[$this->schoolId] = [];
        $this->inSchool($this->schoolId, function (): void {
            try {
                $this->issue();
                self::fail('A revoked School reviewer must not issue.');
            } catch (LogicException) {
                self::assertSame(0, Sanction::query()->count());
                self::assertSame([], $this->outbox('moderation.sanction.issued'));
            }
        });
    }

    private function issue(): string
    {
        $report = Report::factory()->create(['school_id' => $this->schoolId, 'reportable_id' => $this->teacher,
            'status' => 'resolved', 'resolution' => 'sanction']);

        return app(SanctionProcess::class)->issue(['school_id' => $this->schoolId, 'report_id' => $report->id,
            'user_id' => $this->teacher, 'kind' => 'teaching_suspension', 'ends_at' => now('UTC')->subMinute()], $this->issuer);
    }

    private function fact(string $name, int $version, string $id): array
    {
        $row = DB::table('carrier_outbox')->where('name', $name)->where('schema_version', $version)->where('payload->sanction_id', $id)->sole();
        self::assertSame($id, $row->aggregate_id);

        return json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
    }
}
