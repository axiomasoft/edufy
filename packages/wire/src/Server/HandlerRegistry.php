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

    /** @var array<string, callable(OperationRequest, string, string): void> Owner admission and IO, before the atomic local phase. */
    private array $preparers = [];

    /** @var array<string, callable(OperationRequest): string> Local state only, under the command transaction, including replay. */
    private array $revalidators = [];

    /** @var array<string, callable(OperationRequest, string, string): void> Read-only observation before the replay transaction. */
    private array $replayObservers = [];

    /** @var array<string, callable(OperationRequest, \Closure): WireResponse> */
    private array $scopes = [];

    public function __construct(private readonly ContractCatalog $catalog, public readonly string $owner) {}

    /**
     * @param  callable(OperationRequest): HandlerResult  $handler
     * @param  (callable(OperationRequest): string)|null  $authorize  Current authority and stable actor/service binding.
     *                                                                Commands without an authorizer remain unavailable; queries authorize in their handler.
     * @param  (callable(OperationRequest, string, string): void)|null  $prepare  Owns durable admission before IO; receives input hash and current authority binding.
     * @param  (callable(OperationRequest): string)|null  $revalidate  Local authority only; no IO, called inside the atomic phase even on replay.
     * @param  (callable(OperationRequest, string, string): void)|null  $observeReplay  Current read-only state for revalidation.
     * @param  (callable(OperationRequest, \Closure): WireResponse)|null  $scope  Wraps authorization, preparation and atomic dispatch after wire validation.
     */
    public function bind(
        string $operationId,
        callable $handler,
        ?callable $authorize = null,
        ?callable $prepare = null,
        ?callable $revalidate = null,
        ?callable $observeReplay = null,
        ?callable $scope = null,
    ): void {
        if (! isset($this->catalog->operations($this->owner)[$operationId])) {
            throw new InvalidArgumentException("{$operationId} is not declared by {$this->owner}");
        }
        if (isset($this->handlers[$operationId])) {
            throw new InvalidArgumentException("{$operationId} is already bound on {$this->owner}");
        }

        $this->handlers[$operationId] = $handler;
        if ($authorize === null) {
            unset($this->authorizers[$operationId]);
        } else {
            $this->authorizers[$operationId] = $authorize;
        }
        unset($this->preparers[$operationId], $this->revalidators[$operationId]);
        if ($scope !== null) {
            $this->scopes[$operationId] = $scope;
        }
        if ($prepare !== null) {
            $this->preparers[$operationId] = $prepare;
        }
        if ($observeReplay !== null) {
            $this->replayObservers[$operationId] = $observeReplay;
        }
        if ($revalidate !== null) {
            $this->revalidators[$operationId] = $revalidate;
        }
    }

    /** @return (callable(OperationRequest): HandlerResult)|null */
    public function handler(string $operationId): ?callable
    {
        return $this->handlers[$operationId] ?? null;
    }

    public function inScope(OperationRequest $request, \Closure $dispatch): WireResponse
    {
        $scope = $this->scopes[$request->operation->id] ?? null;

        return $scope === null ? $dispatch() : $scope($request, $dispatch);
    }

    public function authorizationBinding(OperationRequest $request): ?string
    {
        $authorize = $this->authorizers[$request->operation->id] ?? null;

        return $authorize === null ? null : $authorize($request);
    }

    public function prepareCommand(OperationRequest $request, string $hash, string $binding): void
    {
        $prepare = $this->preparers[$request->operation->id] ?? null;
        if ($prepare !== null) {
            $prepare($request, $hash, $binding);
        }
    }

    public function hasReplayObserver(string $operationId): bool
    {
        return isset($this->replayObservers[$operationId]);
    }

    public function observeReplay(OperationRequest $request, string $hash, string $binding): void
    {
        $observe = $this->replayObservers[$request->operation->id] ?? null;
        if ($observe !== null) {
            $observe($request, $hash, $binding);
        }
    }

    public function revalidateCommand(OperationRequest $request, string $binding): bool
    {
        $revalidate = $this->revalidators[$request->operation->id] ?? null;

        return $revalidate === null || hash_equals($binding, $revalidate($request));
    }
}
