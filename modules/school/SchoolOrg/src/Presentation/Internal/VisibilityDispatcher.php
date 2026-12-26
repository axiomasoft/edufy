<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Closure;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use LogicException;
use SchoolOrg\Contracts\VisibilityDispatcherPort;

/**
 * school.visibility.check serves several object types of the school service. SchoolOrg owns the single operation and
 * the dispatch on the exact object_type string; each owning module (Journal: submission, Clubs: its verification
 * model) registers a resolver for its own type. An unregistered type is never visible (fail closed) and, as before,
 * the legacy school-scope requirement of the operation still applies to it.
 */
final class VisibilityDispatcher implements VisibilityDispatcherPort
{
    /** @var array<string, Closure(OperationRequest): HandlerResult> */
    private array $resolvers = [];

    /** @param Closure(OperationRequest): HandlerResult $resolver */
    public function register(string $objectType, Closure $resolver): void
    {
        if (isset($this->resolvers[$objectType])) {
            throw new LogicException("school.visibility.check object type {$objectType} already has a resolver");
        }
        $this->resolvers[$objectType] = $resolver;
    }

    public function check(OperationRequest $request): HandlerResult
    {
        $resolver = $this->resolvers[(string) ($request->payload['object_type'] ?? '')] ?? null;
        if ($resolver !== null) {
            return $resolver($request);
        }
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }

        return new HandlerResult(['result' => ['visible' => false, 'revision' => 0]]);
    }
}
