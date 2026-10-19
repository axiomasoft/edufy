<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use SchoolOrg\Domain\Models\School;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (! School::query()->whereKey($input['school'])->exists()) {
    School::factory()->create(['id' => $input['school']]);
}
app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): void {
    foreach ($input['staff'] as $staff) {
        SchoolStaff::query()->updateOrCreate(['school_id' => $input['school'], 'user_id' => $staff['id']],
            ['position' => $staff['position'], 'is_active' => $staff['active'], 'hired_at' => now()->subDay()->toDateString(),
                'fired_at' => $staff['active'] ? null : now()->toDateString()]);
    }
});
echo json_encode(['school' => $input['school'], 'staff' => count($input['staff'])], JSON_THROW_ON_ERROR);
