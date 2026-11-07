<?php

declare(strict_types=1);

namespace Files\Application\ExactVersion;

use DomainException;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Contracts\ExactVersion\ExactVersionExportReceipt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ReconcileExactVersionReceipt
{
    public function __construct(
        private ExactVersionBindingPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     */
    public function reconcile(array $query): ExactVersionExportReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Files receipt reconciliation must not run inside an active SQL transaction.');
        }

        $operationId = trim((string) ($query['operation_id'] ?? ''));
        $callerService = trim((string) ($query['caller_service'] ?? ''));
        $objectType = trim((string) ($query['object_type'] ?? ''));
        $actorId = trim((string) ($query['actor_id'] ?? ''));

        if ($operationId === '' || $callerService === '' || $objectType === '' || $actorId === '') {
            throw new InvalidArgumentException('Receipt reconciliation requires operation_id, caller_service, object_type, and actor_id.');
        }

        if (($query['current_authority_verified'] ?? false) !== true) {
            throw new DomainException('Current actor and owner authority must be verified before receipt status disclosure.');
        }

        if (($query['status_endpoint'] ?? '') === 'ministry_staff_verification' && $objectType !== 'ministry_staff_verification') {
            throw new DomainException('Ministry-staff prepared-status endpoint cannot substitute for school report, contingent export, or content original status.');
        }

        return $this->port->reconcileReceipt($query);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{allowed: bool, reason: string, file_version_id: string, version_number: int, sha256: string, hold_active: bool, witness_kind: ?string}
     */
    public function checkVisibility(array $query): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Files visibility check must not run inside an active SQL transaction.');
        }

        $result = $this->port->checkVisibilityAndDisclosure($query);

        if ($result['hold_active'] === true && $result['allowed'] === true) {
            throw new DomainException('Retention hold preserves custody only and must never grant disclosure.');
        }

        return $result;
    }
}
