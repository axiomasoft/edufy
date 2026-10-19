<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use AzGuard\Contracts\PermissionResolverInterface;
use AzGuard\Registry\Values\PermissionSet;
use Contingent\Domain\Models\SchoolStaff;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;

trait PrivacyReviewFixtures
{
    private string $schoolA;

    private string $schoolB;

    private string $student;

    private string $parent;

    private string $reviewer;

    private string $platformReviewer;

    private function privacyFixtures(): void
    {
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $this->travelTo(now()->startOfSecond());
        $this->schoolA = School::factory()->create()->id;
        $this->schoolB = School::factory()->create()->id;
        $this->student = User::factory()->create()->id;
        $this->parent = User::factory()->create(['birth_date' => now()->subYears(35)->toDateString()])->id;
        $this->reviewer = User::factory()->create()->id;
        $this->platformReviewer = User::factory()->create()->id;
        ParentLink::factory()->create(['parent_id' => $this->parent, 'student_id' => $this->student]);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), fn () => SchoolStaff::factory()->create([
            'school_id' => $this->schoolA, 'user_id' => $this->reviewer, 'position' => 'admin',
        ]));
        $permissions = \Mockery::mock(PermissionResolverInterface::class);
        $permissions->shouldReceive('forUser')->andReturnUsing(fn (User $user, string $panelId) => PermissionSet::fromKeys(
            $user->id === $this->platformReviewer && $panelId === 'api' ? ['api.moderation.prescreen']
                : ($user->id === $this->reviewer && $panelId === 'app' ? ['app.contingent.vetting.review'] : []),
        ));
        $this->app->instance(PermissionResolverInterface::class, $permissions);
    }

    private function consent(string $type, ?string $school, bool $grant = false): string
    {
        $operation = function () use ($type, $school, $grant): string {
            $request = new ConsentRequest(actorId: $this->parent, studentId: $this->student, type: $type,
                scope: $school === null ? ConsentScope::Platform : ConsentScope::School, schoolId: $school, policyVersion: 'v1');

            return ($grant ? app(ConsentService::class)->grant($request) : app(ConsentService::class)->revoke($request))->id;
        };

        return $school === null ? app(TenantContext::class)->runFor(TenantKey::platform(), $operation) : app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
    }
}
