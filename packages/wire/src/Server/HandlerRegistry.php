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

    /** @var array<string, callable(OperationRequest): string> Current result authority, without mutation. */
    private array $authorizers = [];

    public function __construct(private readonly ContractCatalog $catalog, public readonly string $owner) {}

    /**
     * @param  callable(OperationRequest): HandlerResult  $handler
     * @param  (callable(OperationRequest): string)|null  $authorize  Current authority and stable actor/service binding.
     *                                                                Commands without an authorizer remain unavailable; queries authorize in their handler.
     */
    public function bind(string $operationId, callable $handler, ?callable $authorize = null): void
    {
        if (! isset($this->catalog->operations($this->owner)[$operationId])) {
            throw new InvalidArgumentException("{$operationId} is not declared by {$this->owner}");
        }
        $this->handlers[$operationId] = $handler;
        if ($authorize === null) {
            unset($this->authorizers[$operationId]);
        } else {
            $this->authorizers[$operationId] = $authorize;
        }
    }

    /** @return (callable(OperationRequest): HandlerResult)|null */
    public function handler(string $operationId): ?callable
    {
        return $this->handlers[$operationId] ?? null;
    }

    public function authorizationBinding(OperationRequest $request): ?string
    {
        $authorize = $this->authorizers[$request->operation->id] ?? null;

        return $authorize === null ? null : $authorize($request);
    }
}
