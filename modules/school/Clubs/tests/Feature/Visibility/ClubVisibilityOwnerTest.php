<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Visibility;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Tests\Support\ClubVisibilityFixtures;
use Clubs\Tests\Support\OwnerDoubles;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

require_once dirname(__DIR__, 2).'/Support/functions.php';
require_once dirname(__DIR__, 2).'/Support/ClubVisibilityFixtures.php';

/**
 * D21 owner behavior of school.visibility.check for Clubs\Domain\Models\ClubStaffVerification through the real school
 * wire kernel, the shared SchoolOrg registry, the school_runtime LOGIN and real school rows. The persisted owner
 * revision is read back from the table; rights are re-evaluated on every call.
 */
final class ClubVisibilityOwnerTest extends ServiceTestCase
{
    use ClubVisibilityFixtures, CommittedDatabase;

    private const string TYPE = ClubStaffVerification::class;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        OwnerDoubles::bind();
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->allowVisibilityCaller();
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    /** @return array<string, array{string, bool, bool}> purpose => [purpose, applicant, reviewer] */
    public static function purposes(): array
    {
        return [
            'download' => ['downloads.authorize', true, true],
            'has attachment' => ['has_attachment.has_attachment', true, true],
            'status' => ['attachments.status', true, true],
            'attach' => ['attach_file.attach', true, false],
            'prepare' => ['attachments.prepare', true, false],
            'replace' => ['replace_attachments.replace', true, false],
            'publish' => ['publish_file.publish', false, false],
            'archive is not a visibility right' => ['archive_attachments.archive', false, false],
            'unknown purpose' => ['vetting.anything', false, false],
        ];
    }

    #[DataProvider('purposes')]
    public function test_school_verification_rights_follow_the_forwarded_purpose(string $purpose, bool $applicant, bool $reviewer): void
    {
        $school = $this->newSchool();
        [$candidate, $admin, $outsider] = [$this->account(), $this->account(), $this->account()];
        $this->makeReviewer($school, $admin);
        $ids = $this->verificationOf($school, $candidate);
        $stored = $this->persistedRevision($ids['verification'], $school);
        self::assertSame(1, $stored, 'a new verification starts at the persisted baseline 1');

        foreach ([[$candidate, $applicant], [$admin, $reviewer], [$outsider, false]] as [$actor, $expected]) {
            $response = $this->checkVisibility(self::TYPE, $ids['verification'], $actor, $school, $purpose);
            self::assertSame(200, $response->status(), (string) $response->getContent());
            self::assertSame(['visible' => $expected, 'revision' => $stored], $response->json('data.result'), $purpose);
        }
    }

    public function test_the_exact_discriminator_is_required_and_unknown_types_fail_closed(): void
    {
        $school = $this->newSchool();
        $candidate = $this->account();
        $ids = $this->verificationOf($school, $candidate);

        foreach (['club_staff_verification', 'Clubs\\Domain\\Models\\Club', 'clubs\\domain\\models\\clubstaffverification', '\\Clubs\\Domain\\Models\\ClubStaffVerification', 'ClubStaffVerification', ''] as $type) {
            $response = $this->checkVisibility($type, $ids['verification'], $candidate, $school, 'downloads.authorize');
            self::assertSame(200, $response->status(), $type);
            self::assertSame(['visible' => false, 'revision' => 0], $response->json('data.result'), 'unknown type '.$type);
        }
        // The other registered type keeps its own resolver and answer.
        $other = $this->checkVisibility('submission', $ids['verification'], $candidate, $school, 'downloads.authorize');
        self::assertSame(['visible' => false, 'revision' => 0], $other->json('data.result'));
    }

    public function test_an_object_of_another_school_or_scope_is_not_visible_at_all(): void
    {
        [$a, $b] = [$this->newSchool(), $this->newSchool()];
        [$candidate, $admin] = [$this->account(), $this->account()];
        $this->makeReviewer($b, $admin);
        $ids = $this->verificationOf($a, $candidate);
        $platform = $this->verificationOf(null, $candidate);

        foreach ([
            'another school scope' => $this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $b, 'downloads.authorize'),
            'platform scope for a school object' => $this->checkVisibility(self::TYPE, $ids['verification'], $candidate, null, 'downloads.authorize', platform: true),
            'school scope for a platform object' => $this->checkVisibility(self::TYPE, $platform['verification'], $candidate, $a, 'downloads.authorize'),
            'other-school administrator in the object school' => $this->checkVisibility(self::TYPE, $ids['verification'], $admin, $a, 'downloads.authorize'),
        ] as $case => $response) {
            if ($case === 'other-school administrator in the object school') {
                self::assertSame(200, $response->status(), $case);
                self::assertFalse($response->json('data.result.visible'), $case);

                continue;
            }
            self::assertSame(403, $response->status(), $case.' '.$response->getContent());
            self::assertNull($response->json('data.result'), $case);
        }
        self::assertTrue($this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $a, 'downloads.authorize')->json('data.result.visible'));
    }

    public function test_platform_clubs_keep_their_applicant_and_moderator_rights_with_a_trusted_platform_scope(): void
    {
        [$candidate, $moderator, $outsider] = [$this->account(), $this->account(), $this->account()];
        $ids = $this->verificationOf(null, $candidate);
        $this->app->instance(PlatformModerationReader::class, new class($moderator) implements PlatformModerationReader
        {
            public function __construct(private readonly string $moderator) {}

            public function canReviewClubVetting(string $userId): bool
            {
                return $userId === $this->moderator;
            }

            public function actorIdsForClubVetting(): array
            {
                return [$this->moderator];
            }
        });

        $ask = fn (string $actor, string $purpose): array => $this->checkVisibility(self::TYPE, $ids['verification'], $actor, null, $purpose, platform: true)->json('data.result');
        self::assertSame(['visible' => true, 'revision' => 1], $ask($candidate, 'downloads.authorize'));
        self::assertSame(['visible' => true, 'revision' => 1], $ask($candidate, 'attach_file.attach'));
        self::assertSame(['visible' => true, 'revision' => 1], $ask($moderator, 'downloads.authorize'));
        self::assertSame(['visible' => false, 'revision' => 1], $ask($moderator, 'attach_file.attach'));
        self::assertSame(['visible' => false, 'revision' => 1], $ask($moderator, 'publish_file.publish'));
        self::assertSame(['visible' => false, 'revision' => 1], $ask($outsider, 'downloads.authorize'));
    }

    public function test_the_unavailable_platform_moderation_adapter_denies_the_moderator_and_never_the_applicant(): void
    {
        [$candidate, $moderator] = [$this->account(), $this->account()];
        $ids = $this->verificationOf(null, $candidate);

        $applicant = $this->checkVisibility(self::TYPE, $ids['verification'], $candidate, null, 'downloads.authorize', platform: true);
        self::assertTrue($applicant->json('data.result.visible'));
        $reviewer = $this->checkVisibility(self::TYPE, $ids['verification'], $moderator, null, 'downloads.authorize', platform: true);
        self::assertSame(503, $reviewer->status(), (string) $reviewer->getContent());
        self::assertNull($reviewer->json('data.result'));
    }

    public function test_the_revision_is_the_persisted_value_and_the_database_advances_it_for_every_owner_writer(): void
    {
        $school = $this->newSchool();
        [$candidate, $replacement] = [$this->account(), $this->account()];
        $ids = $this->verificationOf($school, $candidate);
        $verification = $ids['verification'];
        $seen = [$this->checkVisibility(self::TYPE, $verification, $candidate, $school, 'downloads.authorize')->json('data.result.revision')];
        self::assertSame([1], $seen);

        $key = new TenantKey('school', $school);
        $tenant = app(TenantContext::class);
        $writers = [
            'eloquent save' => fn () => ClubStaffVerification::query()->findOrFail($verification)->forceFill(['review_notes' => 'one'])->save(),
            'query builder update' => fn () => ClubStaffVerification::query()->whereKey($verification)->update(['review_notes' => 'two', 'case_id' => 'case-1']),
            'bulk sql by the runtime login' => fn () => $this->sql('UPDATE school.org_club_staff_verifications SET prescreen_content = ? WHERE club_staff_id = ?', ['text', $ids['staff']]),
            'forged revision is ignored' => fn () => ClubStaffVerification::query()->whereKey($verification)->update(['revision' => 99, 'review_notes' => 'forged']),
            'linked staff identity change' => fn () => ClubStaff::query()->whereKey($ids['staff'])->update(['user_id' => $replacement]),
            'linked staff identity restored by sql' => fn () => $this->sql('UPDATE school.org_club_staff SET user_id = ? WHERE id = ?', [$candidate, $ids['staff']]),
        ];
        $expected = 1;
        foreach ($writers as $name => $write) {
            $tenant->runFor($key, $write);
            $expected++;
            self::assertSame($expected, $this->persistedRevision($verification, $school), $name);
            $answer = $this->checkVisibility(self::TYPE, $verification, $candidate, $school, 'downloads.authorize')->json('data.result');
            self::assertSame($expected, $answer['revision'], $name);
            self::assertNotContains($answer['revision'], $seen, $name.' repeats an earlier revision');
            $seen[] = $answer['revision'];
        }
        self::assertSame(range(1, 7), $seen);
        // A change of an unrelated staff column or of another verification does not touch this revision.
        $other = $this->verificationOf($school, $this->account());
        $tenant->runFor($key, fn () => ClubStaff::query()->whereKey($other['staff'])->update(['role' => 'leader']));
        $tenant->runFor($key, fn () => ClubStaffVerification::query()->whereKey($other['verification'])->update(['review_notes' => 'x']));
        self::assertSame($expected, $this->persistedRevision($verification, $school));
        self::assertSame(2, $this->persistedRevision($other['verification'], $school));
    }

    public function test_an_insert_always_starts_at_the_baseline_even_when_a_revision_is_forced(): void
    {
        $school = $this->newSchool();
        $candidate = $this->account();
        $ids = $this->verificationOf($school, $candidate);
        $created = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): string => ClubStaffVerification::query()->create([
            'school_id' => $school, 'club_staff_id' => $ids['staff'], 'status' => 'approved', 'revision' => 50,
        ])->id);

        self::assertSame(1, $this->persistedRevision($created, $school));
    }

    public function test_an_unknown_legacy_revision_fails_closed_instead_of_becoming_a_baseline(): void
    {
        $school = $this->newSchool();
        $candidate = $this->account();
        $ids = $this->verificationOf($school, $candidate);
        $admin = $this->pdo('fixture_admin');
        $admin->exec('ALTER TABLE school.org_club_staff_verifications DISABLE TRIGGER club_verification_revision');
        try {
            $admin->prepare('UPDATE school.org_club_staff_verifications SET revision = 0 WHERE id = ?')->execute([$ids['verification']]);
        } finally {
            $admin->exec('ALTER TABLE school.org_club_staff_verifications ENABLE TRIGGER club_verification_revision');
        }

        $response = $this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'downloads.authorize');
        self::assertSame(403, $response->status(), (string) $response->getContent());
        self::assertNull($response->json('data.result'));
    }

    public function test_rights_are_reevaluated_on_every_request_and_the_revision_tracks_the_object_only(): void
    {
        $school = $this->newSchool();
        [$candidate, $admin, $newCandidate] = [$this->account(), $this->account(), $this->account()];
        $staffRow = $this->makeReviewer($school, $admin);
        $ids = $this->verificationOf($school, $candidate);
        $key = new TenantKey('school', $school);
        $tenant = app(TenantContext::class);
        $ask = fn (string $actor, string $purpose = 'downloads.authorize'): array => $this->checkVisibility(self::TYPE, $ids['verification'], $actor, $school, $purpose)->json('data.result');

        self::assertSame(['visible' => true, 'revision' => 1], $ask($admin));
        // Revoking the reviewer's school grant changes the answer at once and not the object revision.
        $tenant->runFor($key, fn () => SchoolStaff::query()->whereKey($staffRow)->update(['is_active' => false, 'fired_at' => '2026-01-01']));
        self::assertSame(['visible' => false, 'revision' => 1], $ask($admin));
        self::assertSame(['visible' => true, 'revision' => 1], $ask($candidate));

        // Re-pointing the verification's staff row to another canonical account moves the applicant right and bumps the revision once.
        $tenant->runFor($key, fn () => ClubStaff::query()->whereKey($ids['staff'])->update(['user_id' => $newCandidate]));
        self::assertSame(['visible' => false, 'revision' => 2], $ask($candidate));
        self::assertSame(['visible' => true, 'revision' => 2], $ask($newCandidate));
        self::assertSame(['visible' => true, 'revision' => 2], $ask($newCandidate, 'attach_file.attach'));
    }

    public function test_a_reviewer_who_is_also_the_applicant_is_the_applicant_only(): void
    {
        $school = $this->newSchool();
        $candidate = $this->account();
        $this->makeReviewer($school, $candidate);
        $ids = $this->verificationOf($school, $candidate);

        self::assertTrue($this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'attach_file.attach')->json('data.result.visible'));
        self::assertTrue($this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'downloads.authorize')->json('data.result.visible'));
        self::assertFalse($this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'publish_file.publish')->json('data.result.visible'));
    }

    public function test_the_caller_must_be_authorized_for_the_operation(): void
    {
        $school = $this->newSchool();
        $candidate = $this->account();
        $ids = $this->verificationOf($school, $candidate);
        config()->set('school.wire.credentials', [['caller' => 'files', 'sha256' => hash('sha256', 'club-visibility-bearer-0000000001'), 'testing' => true, 'operations' => ['school.parent_visibility.check']]]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);

        self::assertSame(403, $this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'downloads.authorize')->status());
    }

    public function test_admission_is_decided_before_any_owner_lookup(): void
    {
        $school = $this->newSchool();
        $candidate = $this->account();
        $ids = $this->verificationOf($school, $candidate);
        // Both HTTP admission and the owner kernel read the unchanged wire contracts.
        app(ContractCatalog::class);
        app(WireKernel::class);
        $real = base_path();
        $catalog = sys_get_temp_dir().'/club-visibility-admission-'.bin2hex(random_bytes(4));
        mkdir($catalog.'/bootstrap/catalog', 0o700, true);
        foreach (['modules.json', 'data-ownership.json', 'capabilities.json'] as $file) {
            copy($real.'/bootstrap/catalog/'.$file, $catalog.'/bootstrap/catalog/'.$file);
        }
        $capabilities = json_decode((string) file_get_contents($catalog.'/bootstrap/catalog/capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($capabilities['capabilities']['school.files.verification_visibility']['available'], 'the shipped catalog admits the handler');
        $capabilities['capabilities']['school.files.verification_visibility']['available'] = false;
        file_put_contents($catalog.'/bootstrap/catalog/capabilities.json', json_encode($capabilities, JSON_THROW_ON_ERROR));

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->app->setBasePath($catalog);
        try {
            $response = $this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'downloads.authorize');
        } finally {
            $this->app->setBasePath($real);
            foreach (glob($catalog.'/bootstrap/catalog/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($catalog.'/bootstrap/catalog');
            rmdir($catalog.'/bootstrap');
            rmdir($catalog);
        }

        self::assertSame(503, $response->status(), (string) $response->getContent());
        self::assertNull($response->json('data.result'));
        self::assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => preg_match('/org_club|idt_|org_schools/', $sql) === 1)), 'no owner SQL before admission');
        // The same request is answered once the capability is admitted again.
        self::assertTrue($this->checkVisibility(self::TYPE, $ids['verification'], $candidate, $school, 'downloads.authorize')->json('data.result.visible'));
    }

    /** Independent connection with the credentials of a configured connection, outside the application's tenant guard (operational SQL). */
    private function pdo(string $connection): \PDO
    {
        $config = DB::connection($connection)->getConfig();

        return new \PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'], $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** @param list<mixed> $bindings */
    private function sql(string $statement, array $bindings): void
    {
        $this->pdo('pgsql')->prepare($statement)->execute($bindings);
    }
}
