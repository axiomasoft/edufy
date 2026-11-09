<?php

declare(strict_types=1);

namespace ContentStudio\Contracts\FilesBinding;

interface ContentOriginalFilesBindingPort
{
    /**
     * @param  array<string, mixed>  $command
     */
    public function bindOriginalToFiles(array $command): ContentOriginalFilesBindingReceipt;

    /**
     * @param  array<string, mixed>  $query
     */
    public function reconcileOriginalBinding(array $query): ContentOriginalFilesBindingReceipt;

    /**
     * @param  array<string, mixed>  $query
     * @return array{allowed: bool, mode: string, reason: string, source_revision: int, rights_revision: int, witness_kind: ?string}
     */
    public function checkOriginalAndSectionVisibility(array $query): array;
}
