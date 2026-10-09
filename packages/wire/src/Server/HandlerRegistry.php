<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\Contracts\ContractCatalog;
use InvalidArgumentException;

/**
 * Binds declared owner operation ids to handlers. Only ids present in the owner's operations.json can be bound; there is no
 * dispatch by PHP class/method name taken from input. Unbound operations answer 501 not_implemented.
 */
final class HandlerRegistry
{
    /** @var array<string, callable(OperationRequest): HandlerResult> */
    private array $handlers = [];

    public function __construct(private readonly ContractCatalog $catalog, public readonly string $owner) {}

    /** @param callable(OperationRequest): HandlerResult $handler */
    public function bind(string $operationId, callable $handler): void
    {
        if (! isset($this->catalog->operations($this->owner)[$operationId])) {
            throw new InvalidArgumentException("{$operationId} is not declared by {$this->owner}");
        }
        $this->handlers[$operationId] = $handler;
    }

    /** @return (callable(OperationRequest): HandlerResult)|null */
    public function handler(string $operationId): ?callable
    {
        return $this->handlers[$operationId] ?? null;
    }
}
