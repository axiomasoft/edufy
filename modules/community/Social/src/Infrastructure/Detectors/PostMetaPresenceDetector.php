<?php

declare(strict_types=1);

namespace Social\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Social\Infrastructure\Composition\OwnerAdmission;

final readonly class PostMetaPresenceDetector
{
    public function exists(string $postMetaId): bool
    {
        OwnerAdmission::require('community.infrastructure.detectors.postmetapresencedetector.exists');

        return DB::table('soc_post_meta')->where('id', $postMetaId)->exists();
    }
}
