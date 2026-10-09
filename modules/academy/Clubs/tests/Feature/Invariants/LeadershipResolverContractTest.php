<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv87 resolves club leadership only through ClubLeadership', function (): void {
    $violations = [];

    foreach (File::allFiles(base_path('modules/academy/Clubs/src')) as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if (in_array($path, [
            'modules/academy/Clubs/src/Infrastructure/Vetting/ClubLeadershipReader.php',
            'modules/academy/Clubs/src/Infrastructure/Vetting/ApprovedClubVerificationReader.php',
            'modules/academy/Clubs/src/Contracts/ClubLeadership.php',
        ], true)) {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/\bcanLead\s*\(/', $source) === 1 && ! preg_match('/\bClubLeadership\b/', $source)) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps leadership predicates on the approved verification pointer contract', function (): void {
    $source = File::get(base_path('modules/academy/Clubs/src/Infrastructure/Vetting/ClubLeadershipReader.php'));

    expect($source)->toContain('ClubLeadership')
        ->and($source)->toContain("where('status', 'approved')")
        ->and($source)->toContain("whereColumn('club_staff_id', 'org_club_staff.id')");
});
