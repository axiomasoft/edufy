<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Database\Factories\ConsentFactory;
use Identity\Database\Factories\ParentLinkFactory;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\DataLifecycleRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ParentConsentOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_consent_breaks_timestamp_ties_by_id_and_keeps_scopes_separate(): void
    {
        $student = User::factory()->create();
        $parent = User::factory()->create();
        $school = School::factory()->create();
        $otherSchool = School::factory()->create();
        $firstId = '01900000-0000-7000-8000-000000000001';
        $lastId = '01900000-0000-7000-8000-000000000002';
        $attributes = ['parent_id' => $parent->id, 'student_id' => $student->id,
            'school_id' => $school->id, 'type' => 'personal_data', 'granted_at' => now()];
        $this->createConsentFixture(attributes: ['id' => $firstId, ...$attributes, 'granted' => true]);
        $this->createConsentFixture(attributes: ['id' => $lastId, ...$attributes, 'granted' => false]);
        $this->createConsentFixture(attributes: [...$attributes, 'school_id' => $otherSchool->id, 'granted' => true]);
        $this->createConsentFixture(attributes: [...$attributes, 'school_id' => null, 'granted' => true]);
        $service = app(ConsentService::class);
        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($service, $student, $school, $lastId): void {
            $current = $service->current(studentId: $student->id, type: 'personal_data', scope: ConsentScope::School, schoolId: $school->id);
            $this->assertSame($lastId, $current?->id);
            $this->assertFalse($current?->granted);
            $this->assertNull($service->current(studentId: $student->id, type: 'media_publication', scope: ConsentScope::School, schoolId: $school->id));
        });
        app(TenantContext::class)->runForSchool(schoolId: $otherSchool->id, operation: fn () => $this->assertTrue($service->isGranted(studentId: $student->id, type: 'personal_data', schoolId: $otherSchool->id)));
        app(TenantContext::class)->runPlatform(operation: fn () => $this->assertTrue($service->isGranted(studentId: $student->id, type: 'personal_data')));
        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: fn () => $this->assertSame(2, Consent::query()->where('student_id', $student->id)->count()));
    }

    public function test_author_scoped_consent_does_not_override_other_authors_or_unscoped_consent(): void
    {
        $student = User::factory()->create();
        $parent = User::factory()->create();
        $author = User::factory()->create();
        $otherAuthor = User::factory()->create();
        $attributes = ['parent_id' => $parent->id, 'student_id' => $student->id,
            'school_id' => null, 'type' => 'personal_data', 'granted_at' => now()];
        $this->createConsentFixture(attributes: [...$attributes, 'granted' => true]);
        $this->createConsentFixture(attributes: ['id' => '01900000-0000-7000-8000-000000000001', ...$attributes, 'scope_type' => 'author', 'scope_id' => $author->id, 'granted' => true]);
        $revocation = $this->createConsentFixture(attributes: ['id' => '01900000-0000-7000-8000-000000000002', ...$attributes, 'scope_type' => 'author', 'scope_id' => $author->id, 'granted' => false]);
        $this->createConsentFixture(attributes: [...$attributes, 'scope_type' => 'author', 'scope_id' => $otherAuthor->id, 'granted' => true]);
        app(TenantContext::class)->runPlatform(operation: function () use ($student, $author, $otherAuthor, $revocation): void {
            $service = app(ConsentService::class);
            $current = $service->currentScoped(studentId: $student->id, type: 'personal_data', scopeType: 'author', scopeId: $author->id);
            $this->assertSame($revocation->id, $current?->id);
            $this->assertFalse($current?->granted);
            $this->assertTrue($service->currentScoped(studentId: $student->id, type: 'personal_data', scopeType: 'author', scopeId: $otherAuthor->id)?->granted);
            $this->assertTrue($service->isGranted(studentId: $student->id, type: 'personal_data'));
        });
        app(TenantContext::class)->runPlatform(operation: fn () => $this->assertSame(4, Consent::query()->where('student_id', $student->id)->count()));
    }

    /** @param array<string, mixed> $attributes */
    private function createConsentFixture(array $attributes): Consent
    {
        $tenant = app(TenantContext::class);
        $operation = fn (): Consent => Consent::factory()->create($attributes);

        return $attributes['school_id'] === null
            ? $tenant->runPlatform(operation: $operation)
            : $tenant->runForSchool(schoolId: $attributes['school_id'], operation: $operation);
    }

    public function test_identity_is_the_single_owner_of_parent_links_and_consents(): void
    {
        $this->assertSame(
            [base_path('modules/identity/Identity/src/Domain/Models/ParentLink.php')],
            glob(base_path('modules/*/*/src/Domain/Models/ParentLink.php')),
        );
        $this->assertSame(
            [base_path('modules/identity/Identity/src/Domain/Models/Consent.php')],
            glob(base_path('modules/*/*/src/Domain/Models/Consent.php')),
        );
        $this->assertSame(
            [base_path('modules/identity/Identity/database/factories/ParentLinkFactory.php')],
            glob(base_path('modules/*/*/database/factories/ParentLinkFactory.php')),
        );
        $this->assertSame(
            [base_path('modules/identity/Identity/database/factories/ConsentFactory.php')],
            glob(base_path('modules/*/*/database/factories/ConsentFactory.php')),
        );

        $this->assertInstanceOf(ParentLinkFactory::class, ParentLink::factory());
        $this->assertInstanceOf(ConsentFactory::class, Consent::factory());
    }

    public function test_original_migration_names_and_identity_lifecycle_registration_are_preserved(): void
    {
        $migrationNames = [
            '2026_09_13_020101_create_idt_parent_links_table',
            '2026_09_13_020102_create_idt_consents_table',
        ];

        foreach ($migrationNames as $migrationName) {
            $this->assertSame(
                [base_path("modules/identity/Identity/database/migrations/{$migrationName}.php")],
                glob(base_path("modules/*/*/database/migrations/{$migrationName}.php")),
            );
        }

        $this->assertSame(
            $migrationNames,
            DB::table('migrations')
                ->whereIn('migration', $migrationNames)
                ->orderBy('migration')
                ->pluck('migration')
                ->all(),
        );

        $lifecycle = app(DataLifecycleRegistry::class);

        $this->assertInstanceOf(IdentityErasureHandler::class, $lifecycle->erasureFor(ParentLink::class));
        $this->assertInstanceOf(IdentityErasureHandler::class, $lifecycle->erasureFor(Consent::class));
    }
}
