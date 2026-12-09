<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Profiles;

use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;
use Vaulter\Drive\Profiles\UploadPolicy;
use Vaulter\Media\Enums\Cas\ScanMode;

final class BillingLegalDocsProfileProvider extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile
            ->key('billing-legal-docs')
            ->disk('files')
            ->permissionDriver('edufy_billing')
            ->grants(true)
            ->shareLinks(false)
            ->comments(false)
            ->revisionLimit(null)
            ->trashRetentionDays(365)
            ->uploads(new UploadPolicy(
                maxFileSize: 524_288_000,
                allowedMimeTypes: ['application/pdf', 'application/xml', 'text/xml', 'application/pkcs7-signature'],
                requireScan: true,
                scanMode: ScanMode::AllContent,
            ));
    }
}
