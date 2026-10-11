<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Onboarding;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Application\Onboarding\SettingsSchoolOnboardingService;
use Identity\Application\Ports\Platform\SettingsPort;
use Identity\Contracts\OnboardingChannel;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

final class SettingsSchoolOnboardingServiceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_implements_all_child_account_creation_modes(): void
    {
        $settings = $this->settings();
        $onboarding = new SettingsSchoolOnboardingService(settings: $settings, tenant: app(TenantContext::class));
        $tenant = app(TenantContext::class);

        foreach (['admin_only', 'parent_self_service', 'hybrid'] as $mode) {
            $school = (string) Str::uuid7();
            $tenant->runFor(new TenantKey('school', $school), function () use ($mode, $onboarding, $school, $settings): void {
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
        $school = (string) Str::uuid7();
        $parent = User::factory()->create()->id;
        $student = User::factory()->create()->id;
        $settings = $this->settings();
        $onboarding = new SettingsSchoolOnboardingService(settings: $settings, tenant: app(TenantContext::class));

        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($parent, $school, $student, $settings, $onboarding): void {
            $settings->put(key: 'idt.child_account_creation_mode', level: 'school', scopeId: $school, value: 'parent_self_service');
            $decision = $onboarding->linkParent(schoolId: $school, parentId: $parent, studentId: $student);

            $this->assertTrue($decision->requiresParentLink);
            $this->assertTrue(ParentLink::query()->where('parent_id', $parent)->where('student_id', $student)->exists());
        });
    }

    private function settings(): SettingsPort
    {
        return new class implements SettingsPort
        {
            /** @var array<string, mixed> */
            public array $values = [];

            public function resolve(string $key, array $scopeIds = []): mixed
            {
                $scope = $scopeIds['school'] ?? 'platform';

                return $this->values[$key.':'.$scope] ?? 'hybrid';
            }

            public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
            {
                $this->values[$key.':'.$scopeId] = $value;
            }

            public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void {}

            public function resolveMany(array $keys, array $scopeIds = []): array
            {
                return [];
            }

            public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
            {
                return [];
            }

            public function registerScope(string $level, callable $authorize): void {}

            public function registerParents(string $level, callable $parents): void {}
        };
    }
}
