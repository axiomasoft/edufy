<?php

declare(strict_types=1);

namespace Files\Contracts\ExactVersion;

interface ExactVersionBindingPort
{
    /**
     * @param  array<string, mixed>  $command
     */
    public function bindExactVersion(array $command): ExactVersionExportReceipt;

    /**
     * @param  array<string, mixed>  $query
     */
    public function reconcileReceipt(array $query): ExactVersionExportReceipt;

    /**
     * @param  array<string, mixed>  $query
     * @return array{allowed: bool, reason: string, file_version_id: string, version_number: int, sha256: string, hold_active: bool, witness_kind: ?string}
     */
    public function checkVisibilityAndDisclosure(array $query): array;
}
