<?php

declare(strict_types=1);

namespace Social\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class PostMetaPresenceDetector
{
    public function exists(string $postMetaId): bool
    {
        return DB::table('soc_post_meta')->where('id', $postMetaId)->exists();
    }
}
