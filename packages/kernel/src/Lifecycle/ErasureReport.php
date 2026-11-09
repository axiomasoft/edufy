<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use InvalidArgumentException;

final readonly class ErasureReport
{
    /** @param array<string, int> $counts */
    public function __construct(public string $action, public array $counts = [], public ?string $retentionBasis = null)
    {
        if (! in_array($action, ['tombstone', 'anonymize', 'deactivate', 'retain'], true)
            || $action === 'retain' && trim($retentionBasis ?? '') === '') {
            throw new InvalidArgumentException('Erasure report requires a known action and a retention basis for retain.');
        }
    }

    /** @return array{action:string,counts:array<string,int>,retention_basis:?string} */
    public function toArray(): array
    {
        return ['action' => $this->action, 'counts' => $this->counts, 'retention_basis' => $this->retentionBasis];
    }
}
