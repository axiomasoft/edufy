<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv87 resolves club leadership only through ClubLeadership', function (): void {
    $violations = [];

    foreach (File::allFiles((dirname(__DIR__, 3).'/src')) as $file) {
        $path = str_replace(dirname(__DIR__, 6).'/', '', $file->getPathname());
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
    $source = File::get((dirname(__DIR__, 3).'/src/Infrastructure/Vetting/ClubLeadershipReader.php'));

    expect($source)->toContain('ClubLeadership')
        ->and($source)->toContain("where('status', 'approved')")
        ->and($source)->toContain("whereColumn('club_staff_id', 'org_club_staff.id')");
});
