<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Profiles;

use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;
use Vaulter\Drive\Profiles\UploadPolicy;
use Vaulter\Media\Enums\Cas\ScanMode;

final class SchoolMaterialsProfileProvider extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile
            ->key('school-materials')
            ->disk('files')
            ->permissionDriver('edufy_materials')
            ->grants(true)
            ->shareLinks(false)
            ->comments(true)
            ->documentTypes('vaulter/rich-text', 'vaulter/markdown', 'vaulter/spreadsheet')
            ->uploads(new UploadPolicy(
                maxFileSize: 104_857_600,
                requireScan: true,
                scanMode: ScanMode::AllContent,
            ));
    }
}
