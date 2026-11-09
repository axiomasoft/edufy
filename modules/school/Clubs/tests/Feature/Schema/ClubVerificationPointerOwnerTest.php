<?php

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Tests\Support\OwnerDoubles;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 2).'/Support/functions.php';

final class ClubVerificationPointerOwnerTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $school;

    private string $applicant;

    private string $reviewer;

    private string $club;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        OwnerDoubles::bind();
        $this->school = clubsSchool()->id;
        $this->applicant = clubsAccount()->id;
        $this->reviewer = clubsAccount()->id;
        $this->club = $this->inSchool(function (): string {
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->reviewer, 'position' => 'admin', 'is_active' => true]);

            return Club::factory()->create(['school_id' => $this->school])->id;
        });
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_wrong_pointer_is_rejected_by_fk_and_resolver_even_without_fk(): void
    {
        OwnerRuntimeFixture::restore();
        $this->inSchool(function (): void {
            $own = ClubStaff::factory()->create(['school_id' => $this->school, 'club_id' => $this->club, 'user_id' => $this->applicant]);
            $foreign = ClubStaff::factory()->create(['school_id' => $this->school, 'club_id' => $this->club, 'user_id' => $this->reviewer]);
            $v = ClubStaffVerification::factory()->create(['school_id' => $this->school, 'club_staff_id' => $foreign->id, 'status' => 'approved']);
            try {
                DB::transaction(fn () => $own->forceFill(['verification_id' => $v->id])->save());
                $this->fail('Composite pointer FK did not reject foreign staff.');
            } catch (QueryException $error) {
                $this->assertSame('23503', $error->getCode());
            }
            // Commit the disposable schema change before the resolver reads it: its metadata connection
            // must not wait for an ACCESS EXCLUSIVE lock held by this test's own DDL transaction.
            $pdo = DB::connection()->getPdo();
            $definition = $pdo->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'school.org_club_staff'::regclass AND conname = 'org_club_staff_own_verification_fk'")->fetchColumn();
            $this->assertIsString($definition);
            $pdo->exec('SET lock_timeout = 5000');
            $pdo->exec('ALTER TABLE school.org_club_staff DROP CONSTRAINT org_club_staff_own_verification_fk');
            try {
                $own->forceFill(['verification_id' => $v->id])->save();
                $this->assertFalse(app(ClubLeadership::class)->canLead(userId: $this->applicant, clubId: $this->club));
            } finally {
                $own->forceFill(['verification_id' => null])->save();
                $pdo->exec('ALTER TABLE school.org_club_staff ADD CONSTRAINT org_club_staff_own_verification_fk '.$definition);
            }
        });
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }
}
