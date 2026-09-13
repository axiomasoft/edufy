<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Onboarding;

use Database\Seeders\DatabaseSeeder;
use Identity\Contracts\OnboardingChannel;
use Identity\Contracts\SchoolOnboardingService;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Tests\TestCase;

final class SettingsSchoolOnboardingServiceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_implements_all_child_account_creation_modes(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tenant = app(TenantContext::class);
        $settings = app(SettingsPort::class);
        $onboarding = app(SchoolOnboardingService::class);

        foreach (['admin_only', 'parent_self_service', 'hybrid'] as $mode) {
            $school = $this->schoolId();
            $tenant->runForSchool(schoolId: $school, operation: function () use ($mode, $onboarding, $school, $settings): void {
                $settings->put(key: 'idt.child_account_creation_mode', level: 'school', scopeId: $school, value: $mode);

                foreach ([OnboardingChannel::SchoolAdmin, OnboardingChannel::ParentSelfService] as $channel) {
                    $allowed = $mode === 'hybrid'
                        || ($mode === 'admin_only' && $channel === OnboardingChannel::SchoolAdmin)
                        || ($mode === 'parent_self_service' && $channel === OnboardingChannel::ParentSelfService);

                    if (! $allowed) {
                        try {
                            $onboarding->choosePath(schoolId: $school, channel: $channel);
                            $this->fail("{$mode} accepted {$channel->value}.");
                        } catch (LogicException) {
                            continue;
                        }
                    }

                    $decision = $onboarding->choosePath(schoolId: $school, channel: $channel);
                    $this->assertSame($mode, $decision->mode);
                    $this->assertSame($channel === OnboardingChannel::SchoolAdmin, $decision->schoolCreatesChildAccount);
                    $this->assertSame($channel === OnboardingChannel::ParentSelfService, $decision->invitesParent);
                    $this->assertSame($channel === OnboardingChannel::ParentSelfService, $decision->requiresParentLink);
                }
            });
        }
    }

    public function test_parent_self_service_links_existing_parent_and_child_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $school = $this->schoolId();
        $parent = User::factory()->create()->id;
        $student = User::factory()->create()->id;
        $tenant = app(TenantContext::class);

        $tenant->runForSchool(schoolId: $school, operation: function () use ($parent, $school, $student): void {
            app(SettingsPort::class)->put(key: 'idt.child_account_creation_mode', level: 'school', scopeId: $school, value: 'parent_self_service');
            $decision = app(SchoolOnboardingService::class)->linkParent(schoolId: $school, parentId: $parent, studentId: $student);

            $this->assertTrue($decision->requiresParentLink);
            $this->assertTrue(ParentLink::query()->where(column: 'parent_id', operator: '=', value: $parent)->where(column: 'student_id', operator: '=', value: $student)->exists());
        });
    }

    private function schoolId(): string
    {
        $id = (string) Str::uuid();
        DB::table('org_schools')->insert(values: ['id' => $id, 'name' => "Onboarding test school {$id}"]);

        return $id;
    }
}
