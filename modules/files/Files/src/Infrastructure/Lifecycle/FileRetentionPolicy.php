<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\Capabilities;
use Files\Domain\Models\File;

final readonly class FileRetentionPolicy implements RetentionPolicy
{
    public function __construct(private Capabilities $manifest) {}

    public function model(): string
    {
        return File::class;
    }

    public function mechanism(): string
    {
        return 'tombstone';
    }

    public function settingKey(): string
    {
        return 'privacy.att_retention_days';
    }

    public function guards(): array
    {
        return ['retention_hold_until', 'investigation', 'academic_archive', 'legal_hold', 'unknown_hold'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $this->manifest->requireCapability('files.retention.settings');

        return app(FileBytePurge::class)->purge(at: $at);
    }
}
