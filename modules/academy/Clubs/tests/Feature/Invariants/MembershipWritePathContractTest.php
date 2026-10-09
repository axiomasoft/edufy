<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv85 exposes club membership writes only through ClubMembershipWriter', function (): void {
    $violations = [];

    foreach (File::allFiles(base_path('modules/academy/Clubs/src')) as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if (str_contains($path, '/Application/Membership/')) {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/ClubMember::(?:create|update|delete|save)\s*\(/', $source) === 1) {
            $violations[] = $path;
        }
        if (preg_match('/org_club_members.*(?:update|insert|delete)/i', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps direct membership status updates in the state-machine write owner', function (): void {
    $source = File::get(base_path('modules/academy/Clubs/src/Application/Membership/ClubMembershipWriter.php'));

    expect($source)->toContain('transitionAction')
        ->and($source)->toContain('ClubMember::query()->whereKey($this->stringField(data: $subject, key: \'id\'))->update($updates)');
});
