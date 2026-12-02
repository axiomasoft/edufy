<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv87 resolves club leadership only through ClubLeadership', function (): void {
    $violations = [];

    foreach (File::allFiles((dirname(__DIR__, 3).'/src')) as $file) {
        $path = str_replace(dirname(__DIR__, 6).'/', '', $file->getPathname());
        if (in_array($path, [
            'modules/school/Clubs/src/Infrastructure/Vetting/ClubLeadershipReader.php',
            'modules/school/Clubs/src/Infrastructure/Vetting/ApprovedClubVerificationReader.php',
            'modules/school/Clubs/src/Contracts/ClubLeadership.php',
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
