<?php

declare(strict_types=1);

use Analytics\Application\Ports\School\SchoolMembershipData;
use Analytics\Application\Ports\School\SchoolMembershipReader;
use Analytics\Domain\Models\ParentDigest;
use Analytics\Domain\Policies\ParentDigestPolicy;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;

it('keeps platform digests private to their parent while allowing school directors their school digest', function (): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $tenant = new TenantContextResolver;
    $memberships = Mockery::mock(SchoolMembershipReader::class);
    $memberships->shouldReceive('inSchool')->once()->with('director', $school)
        ->andReturn(new SchoolMembershipData(false, false, ['director'], []));
    $policy = new ParentDigestPolicy($tenant, $memberships);
    $platform = new ParentDigest(['parent_id' => 'parent', 'school_id' => null]);
    $local = new ParentDigest(['parent_id' => 'parent', 'school_id' => $school]);

    $tenant->runFor(new TenantKey('school', $school), function () use ($policy, $platform, $local): void {
        expect($policy->view('director', $platform))->toBeFalse()
            ->and($policy->view('parent', $platform))->toBeTrue()
            ->and($policy->view('director', $local))->toBeTrue()
            ->and($policy->view('parent', $local))->toBeTrue();
    });
});
