<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

function contingentSource(string $path): string
{
    return File::get(dirname(base_path(), 2).'/'.$path);
}

it('Inv95 exposes coordinator enrollment writes only through EnrollmentService', function (): void {
    $violations = [];

    foreach (File::allFiles(dirname(base_path(), 2).'/modules/school/Contingent/src/Application') as $file) {
        $path = str_replace(dirname(base_path(), 2).'/', '', $file->getPathname());
        if (str_contains($path, '/Application/Enrollment/')) {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/(?:SchoolEnrollment|StudentEnrollment|EnrollmentLeave)::(?:create|update|delete|save)\s*\(/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps subgroup membership writes behind the SchoolOrg contract', function (): void {
    $violations = [];

    foreach (File::allFiles(dirname(base_path(), 2).'/modules/school/Contingent/src') as $file) {
        $source = File::get($file->getPathname());
        if (preg_match('/ClassGroupMember::(?:create|update|delete|save)\s*\(/', $source) === 1) {
            $violations[] = str_replace(dirname(base_path(), 2).'/', '', $file->getPathname());
        }
    }

    expect($violations)->toBe([]);
});

it('does not let Contingent access moderation carriers directly', function (): void {
    $matches = [];

    foreach (File::allFiles(dirname(base_path(), 2).'/modules/school/Contingent/src') as $file) {
        preg_match_all('/\bmod_[a-z_]+\b|\bModKit\b/', File::get($file->getPathname()), $found);
        $matches = [...$matches, ...$found[0]];
    }

    expect($matches)->toBe([]);
});

it('activates school staff only from vetting approval', function (): void {
    $violations = [];

    foreach (File::allFiles(dirname(base_path(), 2).'/modules/school/Contingent/src') as $file) {
        $path = str_replace(dirname(base_path(), 2).'/', '', $file->getPathname());
        $source = File::get($file->getPathname());
        if ($path === 'modules/school/Contingent/src/Application/Vetting/VettingProcessHandler.php') {
            continue;
        }
        if ($path === 'modules/school/Contingent/src/Infrastructure/Moderation/PlatformBanStaffMembershipWriter.php') {
            continue;
        }

        if (preg_match('/SchoolStaff::.*(?:update|save).*is_active[\s\S]{0,120}true/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps direct coordinator status updates in the state-machine write owner', function (): void {
    $source = contingentSource('modules/school/Contingent/src/Domain/Fsm/VettingMachine.php');

    expect($source)->toContain("name: 'vetting.approve'")
        ->and($source)->not->toContain("StaffVerification::query()->whereKey(\$subject['id'])->update(['status'");
});
