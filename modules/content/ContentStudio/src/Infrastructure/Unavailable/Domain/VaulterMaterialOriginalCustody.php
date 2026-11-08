<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable\Domain;

use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

/**
 * Default production adapter for external `vaulter` material original custody.
 * Fails closed until external `vaulter` protocol wiring is attached in P11.
 */
final class VaulterMaterialOriginalCustody implements MaterialOriginalCustodyPort
{
    public function verifyOriginalVersion(
        string $fileVersionId,
        int $versionNumber,
        string $sha256,
        int $sizeBytes,
        string $contentType,
        string $actorId,
    ): array {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External vaulter file-version verification must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.vaulter.material_original_custody',
            'vaulter',
            'pending:content.vaulter.material_original_custody',
        );
    }
}
