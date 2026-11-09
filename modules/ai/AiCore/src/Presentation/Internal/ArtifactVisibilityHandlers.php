<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\ChatTranscript\ArtifactVisibility;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

final readonly class ArtifactVisibilityHandlers
{
    public function __construct(private TenantContext $tenant, private ArtifactVisibility $visibility) {}

    public function read(OperationRequest $request): HandlerResult
    {
        if ($request->caller->service !== 'community' || $request->scope['owner'] !== 'ai'
            || $request->scope['type'] !== 'school' || $request->scope['purpose'] !== 'artifacts.visibility') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $account = $request->payload['actor_id'] ?? null;
        $ids = $request->payload['artifact_ids'] ?? null;
        if (! is_string($account) || ! is_array($ids) || ! array_is_list($ids)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $refs = [];
        foreach ($ids as $id) {
            if (! is_string($id)) {
                throw new WireException(ErrorCode::Invalid);
            }
            $refs[] = $id;
        }

        return $this->tenant->runFor(RunScope::key($request), function () use ($account, $refs, $request): HandlerResult {
            $grants = $this->visibility->visible($account, $refs, $request->actorCredential);
            $rows = [];
            foreach ($refs as $id) {
                $rows[] = ['artifact_id' => $id, 'visible' => $grants[$id] ?? false];
            }

            return new HandlerResult(['result' => ['grants' => $rows]]);
        });
    }
}
