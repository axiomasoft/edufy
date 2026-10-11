<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Consents;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Application\Consents\ConsentAuthorizationException;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AppendOnlyConsentServiceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_revoke_inserts_a_new_row_and_preserves_the_original_grant(): void
    {
        [$school, $parent, $student] = $this->schoolFamily();
        $tenant = app(TenantContext::class);

        $tenant->runFor(new TenantKey('school', $school), function () use ($parent, $school, $student): void {
            $service = app(ConsentService::class);
            $grant = $service->grant($this->request(actorId: $parent, studentId: $student, schoolId: $school));
            $original = Consent::query()->findOrFail($grant->id)->getAttributes();
            $revoke = $service->revoke($this->request(actorId: $parent, studentId: $student, schoolId: $school));

            $this->assertNotSame($grant->id, $revoke->id);
            $this->assertSame($original, Consent::query()->findOrFail($grant->id)->getAttributes());
            $this->assertSame(2, Consent::query()->count());
        });
    }

    public function test_current_consent_is_last_writer_wins_per_scope_without_parent_priority(): void
    {
        [$school, $firstParent, $student] = $this->schoolFamily();
        $secondParent = User::factory()->create()->id;
        ParentLink::query()->create(attributes: ['parent_id' => $secondParent, 'student_id' => $student, 'relation' => 'parent', 'is_primary' => false]);
        $tenant = app(TenantContext::class);

        $tenant->runFor(new TenantKey('school', $school), function () use ($firstParent, $school, $secondParent, $student): void {
            $service = app(ConsentService::class);
            $service->grant($this->request(actorId: $firstParent, studentId: $student, schoolId: $school));
            $service->revoke($this->request(actorId: $secondParent, studentId: $student, schoolId: $school));

            $current = $service->current(studentId: $student, type: 'pd_processing', scope: ConsentScope::School, schoolId: $school);

            $this->assertNotNull($current);
            $this->assertSame($secondParent, $current->actorId);
            $this->assertFalse($current->granted);
        });
    }

    public function test_school_and_platform_consents_have_distinct_grouping_and_school_scope_requires_a_school(): void
    {
        [$firstSchool, $parent, $student] = $this->schoolFamily();
        $secondSchool = $this->key()->storedId();
        $tenant = app(TenantContext::class);

        $tenant->runFor(new TenantKey('school', $firstSchool), function () use ($firstSchool, $parent, $student): void {
            app(ConsentService::class)->grant($this->request(actorId: $parent, studentId: $student, schoolId: $firstSchool));
        });
        $tenant->runFor(new TenantKey('school', $secondSchool), function () use ($parent, $secondSchool, $student): void {
            app(ConsentService::class)->revoke($this->request(actorId: $parent, studentId: $student, schoolId: $secondSchool));
        });
        $tenant->runFor(TenantKey::platform(), operation: function () use ($parent, $student): void {
            $service = app(ConsentService::class);
            $platformRequest = new ConsentRequest(actorId: $parent, studentId: $student, type: 'pd_processing', scope: ConsentScope::Platform, schoolId: null, policyVersion: 'v1');
            $service->grant($platformRequest);

            $current = $service->current(studentId: $student, type: 'pd_processing', scope: ConsentScope::Platform, schoolId: null);
            $this->assertNotNull($current);
            $this->assertTrue($current->granted);
        });
        $tenant->runFor(new TenantKey('school', $firstSchool), function () use ($firstSchool, $student): void {
            $current = app(ConsentService::class)->current(studentId: $student, type: 'pd_processing', scope: ConsentScope::School, schoolId: $firstSchool);
            $this->assertNotNull($current);
            $this->assertTrue($current->granted);
            $this->expectException(\InvalidArgumentException::class);
            app(ConsentService::class)->current(studentId: $student, type: 'pd_processing', scope: ConsentScope::School, schoolId: null);
        });
    }

    public function test_self_consent_uses_only_a_caller_supplied_age_threshold(): void
    {
        $school = $this->key()->storedId();
        $student = User::factory()->create(['birth_date' => now()->subYears(16)->toDateString()])->id;
        $tenant = app(TenantContext::class);

        $tenant->runFor(new TenantKey('school', $school), function () use ($school, $student): void {
            $service = app(ConsentService::class);
            $request = $this->request(actorId: $student, studentId: $student, schoolId: $school);

            try {
                $service->grant($request);
                $this->fail('Self-consent was accepted without an externally supplied threshold.');
            } catch (ConsentAuthorizationException $exception) {
                $this->assertSame('consent-self-threshold-unavailable', $exception->getMessage());
            }

            $accepted = $service->grant(new ConsentRequest(actorId: $student, studentId: $student, type: 'pd_processing', scope: ConsentScope::School, schoolId: $school, policyVersion: 'v1', selfConsentAge: 16));

            $this->assertTrue($accepted->granted);
        });
    }

    public function test_permits_no_production_update_or_delete_path_for_idt_consents(): void
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3).'/src'));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $hasRawMutation = preg_match('/(?:UPDATE|DELETE\s+FROM)\s+["`]?idt_consents\b/i', $source) === 1;
            $hasBuilderMutation = preg_match('/(?:DB::table|->from)\(\s*["\']idt_consents["\']\s*\).*?->\s*(?:update|delete|forceDelete)\s*\(/is', $source) === 1;
            $hasModelMutation = preg_match('/\bConsent::(?:query\(\))?.*?->\s*(?:update|delete|forceDelete)\s*\(/is', $source) === 1;
            if ($hasRawMutation || $hasBuilderMutation || $hasModelMutation) {
                $violations[] = $file->getPathname();
            }
        }
        $this->assertSame([], $violations);
    }

    /** @return array{string, string, string} */
    private function schoolFamily(): array
    {
        $school = $this->key()->storedId();
        $parent = User::factory()->create()->id;
        $student = User::factory()->create()->id;
        ParentLink::query()->create(attributes: ['parent_id' => $parent, 'student_id' => $student, 'relation' => 'parent', 'is_primary' => true]);

        return [$school, $parent, $student];
    }

    private function schoolId(): string
    {
        return (string) Str::uuid7();
    }

    private function request(string $actorId, string $studentId, string $schoolId): ConsentRequest
    {
        return new ConsentRequest(actorId: $actorId, studentId: $studentId, type: 'pd_processing', scope: ConsentScope::School, schoolId: $schoolId, policyVersion: 'v1', evidenceHash: str_repeat('a', 64));
    }
}
