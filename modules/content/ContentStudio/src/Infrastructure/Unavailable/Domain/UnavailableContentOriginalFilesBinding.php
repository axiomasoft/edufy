<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable\Domain;

use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingPort;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingReceipt;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

final readonly class UnavailableContentOriginalFilesBinding implements ContentOriginalFilesBindingPort
{
    public function bindOriginalToFiles(array $command): ContentOriginalFilesBindingReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Content original Files binding must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.files.original_binding',
            'files',
            'content_files_binding_authority_unavailable',
        );
    }

    public function reconcileOriginalBinding(array $query): ContentOriginalFilesBindingReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Content original Files reconciliation must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.files.original_reconcile',
            'files',
            'content_files_binding_authority_unavailable',
        );
    }

    public function checkOriginalAndSectionVisibility(array $query): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Content original Files visibility check must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.files.original_visibility',
            'files',
            'content_files_binding_authority_unavailable',
        );
    }
}
