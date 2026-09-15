<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/bootstrap.php';

it('inv96 stores no continuity flag on enrollment grains', function (): void {
    expect(Schema::hasColumn((new StudentEnrollment)->getTable(), 'continuity'))
        ->toBeFalse()
        ->and(Schema::hasColumn((new SchoolEnrollment)->getTable(), 'continuity'))
        ->toBeFalse();
});
