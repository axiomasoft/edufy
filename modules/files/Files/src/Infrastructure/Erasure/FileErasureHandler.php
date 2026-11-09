<?php

declare(strict_types=1);

namespace Files\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Runtime\Capabilities;
use Files\Infrastructure\Lifecycle\SubjectFileTombstone;

final readonly class FileErasureHandler implements ErasureHandler
{
    public function __construct(private Capabilities $manifest) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $this->manifest->requireCapability('files.erasure.coordinator');

        return app(SubjectFileTombstone::class)->erase(subjectUserId: $subjectUserId, deadline: $deadline);
    }
}
