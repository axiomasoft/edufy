<?php

declare(strict_types=1);

namespace Contingent\Contracts\FilesExport;

interface ContingentExportFilesPort
{
    /**
     * @param  array<string, mixed>  $command
     */
    public function publishContingentExport(array $command): ContingentExportFilesReceipt;

    /**
     * @param  array<string, mixed>  $command
     */
    public function recoverContingentExport(array $command): ContingentExportFilesReceipt;

    /**
     * @param  array<string, mixed>  $query
     * @return array{allowed: bool, purpose: string, phase: string, reason: string, witness_kind: ?string}
     */
    public function verifyExportVisibility(array $query): array;
}
