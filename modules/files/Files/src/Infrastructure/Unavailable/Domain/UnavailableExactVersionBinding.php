<?php

declare(strict_types=1);

namespace Files\Infrastructure\Unavailable\Domain;

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Contracts\ExactVersion\ExactVersionExportReceipt;
use Illuminate\Support\Facades\DB;

final readonly class UnavailableExactVersionBinding implements ExactVersionBindingPort
{
    public function bindExactVersion(array $command): ExactVersionExportReceipt
    {
        $this->assertNotInTransaction();

        throw new CapabilityUnavailable(
            'files.vaulter.exact_version_binding',
            'files',
            'exact_version_receipt_protocol_not_configured',
        );
    }

    public function reconcileReceipt(array $query): ExactVersionExportReceipt
    {
        $this->assertNotInTransaction();

        throw new CapabilityUnavailable(
            'files.vaulter.exact_version_reconcile',
            'files',
            'exact_version_status_protocol_not_configured',
        );
    }

    public function checkVisibilityAndDisclosure(array $query): array
    {
        $this->assertNotInTransaction();

        throw new CapabilityUnavailable(
            'files.vaulter.exact_version_visibility',
            'files',
            'exact_version_visibility_protocol_not_configured',
        );
    }

    private function assertNotInTransaction(): void
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Files exact-version operations must not run inside an active SQL transaction.');
        }
    }
}
