<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Application\Permissions\ObjectPermission;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Named object-authority double only. Identity, command dispatch, registry, SQL and runtime LOGIN remain real. */
final class CommandPermission implements ObjectPermission
{
    public array $reads = [];

    public function __construct(private string $school, private bool $allow = true, private int $revision = 1) {}

    public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Object permission IO entered a command transaction.');
        }
        $this->reads[] = ['account' => $accountId, 'object' => $objectId, 'scope' => $scopeId, 'revision' => $expectedRevision, 'transaction_level' => DB::transactionLevel()];

        return $this->allow && $scopeId === $this->school && $accountId !== null
            && ($expectedRevision === null || $expectedRevision === $this->revision);
    }
}
