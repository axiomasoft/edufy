<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use InvalidArgumentException;

final readonly class ErasureReport
{
    public string $action;

    public ErasureAction $actionEnum;

    /** @param array<string, int> $counts */
    public function __construct(ErasureAction|string $action, public array $counts = [], public ?string $retentionBasis = null)
    {
        $resolved = $action instanceof ErasureAction ? $action : ErasureAction::tryFrom($action);
        if ($resolved === null || ($resolved === ErasureAction::Retain && trim($retentionBasis ?? '') === '')) {
            throw new InvalidArgumentException('Erasure report requires a known action and a retention basis for retain.');
        }
        $this->actionEnum = $resolved;
        $this->action = $resolved->value;
    }

    /** @return array{action:string,counts:array<string,int>,retention_basis:?string} */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['action' => $this->action, 'counts' => $this->counts, 'retention_basis' => $this->retentionBasis];
    }
}
