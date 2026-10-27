<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\ContractCatalog;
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
use Illuminate\Support\Str;
use Tests\TestCase;

final class ParentConsentOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_consent_breaks_timestamp_ties_by_id_and_keeps_scopes_separate(): void
    {
        $student = User::factory()->create();
        $parent = User::factory()->create();
        $school = (object) ['id' => (string) Str::uuid7()];
        $otherSchool = (object) ['id' => (string) Str::uuid7()];
        $firstId = '01900000-0000-7000-8000-000000000001';
        $lastId = '01900000-0000-7000-8000-000000000002';
        $attributes = ['parent_id' => $parent->id, 'student_id' => $student->id,
            'school_id' => $school->id, 'type' => 'personal_data', 'granted_at' => now()];
        $this->createConsentFixture(attributes: ['id' => $firstId, ...$attributes, 'granted' => true]);
        $this->createConsentFixture(attributes: ['id' => $lastId, ...$attributes, 'granted' => false]);
        $this->createConsentFixture(attributes: [...$attributes, 'school_id' => $otherSchool->id, 'granted' => true]);
        $this->createConsentFixture(attributes: [...$attributes, 'school_id' => null, 'granted' => true]);
        $service = app(ConsentService::class);
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($service, $student, $school, $lastId): void {
            $current = $service->current(studentId: $student->id, type: 'personal_data', scope: ConsentScope::School, schoolId: $school->id);
            $this->assertSame($lastId, $current?->id);
            $this->assertFalse($current?->granted);
            $this->assertNull($service->current(studentId: $student->id, type: 'media_publication', scope: ConsentScope::School, schoolId: $school->id));
        });
        app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool->id), fn () => $this->assertTrue($service->isGranted(studentId: $student->id, type: 'personal_data', schoolId: $otherSchool->id)));
        app(TenantContext::class)->runFor(TenantKey::platform(), operation: fn () => $this->assertTrue($service->isGranted(studentId: $student->id, type: 'personal_data')));
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => $this->assertSame(2, Consent::query()->where('student_id', $student->id)->count()));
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
        app(TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($student, $author, $otherAuthor, $revocation): void {
            $service = app(ConsentService::class);
            $current = $service->currentScoped(studentId: $student->id, type: 'personal_data', scopeType: 'author', scopeId: $author->id);
            $this->assertSame($revocation->id, $current?->id);
            $this->assertFalse($current?->granted);
            $this->assertTrue($service->currentScoped(studentId: $student->id, type: 'personal_data', scopeType: 'author', scopeId: $otherAuthor->id)?->granted);
            $this->assertTrue($service->isGranted(studentId: $student->id, type: 'personal_data'));
        });
        app(TenantContext::class)->runFor(TenantKey::platform(), operation: fn () => $this->assertSame(4, Consent::query()->where('student_id', $student->id)->count()));
    }

    /** @param array<string, mixed> $attributes */
    private function createConsentFixture(array $attributes): Consent
    {
        $tenant = app(TenantContext::class);
        $operation = fn (): Consent => Consent::factory()->create($attributes);

        return $attributes['school_id'] === null
            ? $tenant->runFor(TenantKey::platform(), operation: $operation)
            : $tenant->runFor(new TenantKey('school', $attributes['school_id']), $operation);
    }

    public function test_identity_is_the_single_owner_of_parent_links_and_consents(): void
    {
        $root = dirname(base_path(), 2);
        $this->assertSame(
            [$root.'/modules/identity/Identity/src/Domain/Models/ParentLink.php'],
            glob($root.'/modules/*/*/src/Domain/Models/ParentLink.php'),
        );
        $this->assertSame(
            [$root.'/modules/identity/Identity/src/Domain/Models/Consent.php'],
            glob($root.'/modules/*/*/src/Domain/Models/Consent.php'),
        );
        $this->assertSame(
            [$root.'/modules/identity/Identity/database/factories/ParentLinkFactory.php'],
            glob($root.'/modules/*/*/database/factories/ParentLinkFactory.php'),
        );
        $this->assertSame(
            [$root.'/modules/identity/Identity/database/factories/ConsentFactory.php'],
            glob($root.'/modules/*/*/database/factories/ConsentFactory.php'),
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

        $root = dirname(base_path(), 2);
        foreach ($migrationNames as $migrationName) {
            $this->assertSame(
                [$root."/modules/identity/Identity/database/migrations/{$migrationName}.php"],
                glob($root."/modules/*/*/database/migrations/{$migrationName}.php"),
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

        $lifecycle = app(LifecycleRegistrar::class);
        $this->assertInstanceOf(LocalLifecycleRegistry::class, $lifecycle);
        $identity = $lifecycle->snapshot()['erasures']['identity'];
        $this->assertSame(IdentityErasureHandler::class, $identity['handler']);
        $this->assertContains(ParentLink::class, $identity['models']);
        $this->assertContains(Consent::class, $identity['models']);
        $catalog = json_decode(file_get_contents(app(ContractCatalog::class)->contractsDir.'/identity/platform/v1/lifecycle.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('identity', $catalog['service']);
        $this->assertSame([], $catalog['policies']);
        $this->assertCount(1, $catalog['erasure']);
        $entry = $catalog['erasure'][0];
        sort($entry['models']);
        $this->assertSame('identity', $entry['contour']);
        $this->assertEquals(array_diff_key($entry, ['contour' => true]), array_diff_key($identity, ['policies_present_at_registration' => true]));

        $missing = DB::select(<<<'SQL'
            SELECT c.conrelid::regclass::text AS carrier, a.attname AS column_name
            FROM pg_constraint c
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
            WHERE c.contype = 'f' AND c.confrelid = 'users'::regclass AND c.conrelid <> 'users'::regclass
              AND NOT EXISTS (
                SELECT 1 FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
                WHERE t.tgrelid = c.conrelid AND p.proname = 'idt_guard_canonical_reference'
                  AND t.tgenabled = 'O' AND (t.tgtype::int & 23) = 23
                  AND a.attname = ANY(string_to_array(encode(t.tgargs, 'escape'), E'\\000'))
              )
            SQL);
        $this->assertSame([], $missing);
        $this->assertNotEmpty(DB::select("SELECT oid FROM pg_trigger WHERE tgname = 'idt_canonical_reference' AND tgrelid = 'sessions'::regclass"));
    }
}
