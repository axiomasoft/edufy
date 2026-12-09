<?php

declare(strict_types=1);

namespace Showcase\Application\Crm;

use Illuminate\Support\Facades\DB;
use LogicException;
use Showcase\Application\Ports\Files\CrmVaultPort;

final readonly class EnrollmentVaultSynchronizer
{
    public function __construct(private CrmVaultPort $vault) {}

    public function ensureFolder(string $schoolId, string $requestId, string $operationId, string $actorId): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Enrollment vault synchronization requires no enclosing transaction.');
        }
        $saga = DB::table('shw_enrollment_order_sagas')->where([
            'enrollment_request_id' => $requestId, 'scope_id' => $schoolId, 'folder_operation_id' => $operationId,
        ]);
        $row = $saga->sole();
        if ($row->vault_folder_node_id !== null) {
            return $row->vault_folder_node_id;
        }

        $node = $this->vault->ensureLeadFolder($schoolId, $requestId, $operationId, $actorId);
        $saga->clone()->whereNull('vault_folder_node_id')->update(['vault_folder_node_id' => $node]);
        if ($saga->value('vault_folder_node_id') !== $node) {
            throw new LogicException('Files returned conflicting folder IDs for the same operation.');
        }

        return $node;
    }
}
