<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Profiles;

use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;
use Vaulter\Drive\Profiles\UploadPolicy;
use Vaulter\Media\Enums\Cas\ScanMode;

final class CrmSchoolVaultProfileProvider extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile
            ->key('crm-school-vault')
            ->disk('files')
            ->permissionDriver('edufy_crm')
            ->grants(true)
            ->shareLinks(false)
            ->comments(true)
            ->uploads(new UploadPolicy(
                maxFileSize: 52_428_800,
                requireScan: true,
                scanMode: ScanMode::AllContent,
            ));
    }
}
