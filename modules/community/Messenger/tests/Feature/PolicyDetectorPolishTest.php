<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Str;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Detectors\SchoolPolicyTooSoftDetector;

final class PolicyDetectorPolishTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_detects_softer_permission_and_age_but_keeps_equal_and_stricter_policies(): void
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        $catalog['capabilities']['community.infrastructure.detectors.schoolpolicytoosoftdetector.policyIds']['available'] = true;
        $temporary = TestResourceGuard::storageRoot().'/policy-detector-'.Str::uuid7();
        mkdir($temporary.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $temporary.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $original = $this->app->basePath();
        $this->app->setBasePath($temporary);
        try {
            $tenant = app(TenantContext::class);
            $rows = [
                ['allowed', 'forbidden', null, null, true],
                ['own_club_only', 'own_class_only', null, null, true],
                ['own_class_only', 'own_club_only', null, null, false],
                ['allowed', 'allowed', 10, 13, true],
                ['allowed', 'allowed', 13, 13, false],
                ['forbidden', 'allowed', null, null, false],
            ];
            $expected = [];
            foreach ($rows as $index => [$schoolPermission, $floor, $age, $floorAge, $soft]) {
                $role = 'polish_'.$index;
                $tenant->runFor(TenantKey::platform(), fn () => MessagePolicy::query()->create([
                    'school_id' => null, 'actor_role' => $role, 'target_role' => 'teacher', 'permission' => $floor, 'min_target_age' => $floorAge,
                ]));
                $school = (string) Str::uuid7();
                $policy = $tenant->runFor(new TenantKey('school', $school), fn () => MessagePolicy::query()->create([
                    'school_id' => $school, 'actor_role' => $role, 'target_role' => 'teacher', 'permission' => $schoolPermission, 'min_target_age' => $age,
                ]));
                if ($soft) {
                    $expected[] = $policy->id;
                }
            }
            sort($expected);
            self::assertSame($expected, app(SchoolPolicyTooSoftDetector::class)->policyIds());
        } finally {
            $this->app->setBasePath($original);
        }
    }
}
