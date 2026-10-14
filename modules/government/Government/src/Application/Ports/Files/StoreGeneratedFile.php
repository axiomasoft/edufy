<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/**
 * C2.2: hands bytes Government generated (an export) to Files and binds them to a Government object. Files stores and
 * scans the bytes; every download asks Government again (government.visibility.check), so the binding grants nothing.
 */
interface StoreGeneratedFile
{
    /** @return string the file id */
    public function store(string $schoolId, string $purpose, string $contentType, string $bytes, string $attachableType, string $attachableId, string $actorCredential): string;
}
