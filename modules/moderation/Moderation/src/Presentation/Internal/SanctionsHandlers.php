<?php

declare(strict_types=1);

namespace Moderation\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class SanctionsHandlers
{
    public function __construct(private ModerationQueryScope $scope, private ActiveTeachingSanctionLookup $sanctions) {}

    public function check(OperationRequest $request): HandlerResult
    {
        return $this->scope->run($request, function () use ($request): HandlerResult {
            // Only teaching has an existing owner policy. Unknown policies must never report an allowance.
            if ($request->payload['capability'] !== 'teaching') {
                throw new WireException(ErrorCode::Unavailable, [['pointer' => '/payload/capability', 'reason' => 'moderation.capability_policy_unavailable']]);
            }
            $ids = $this->sanctions->blockingSanctionIds($request->payload['actor_id']);

            return new HandlerResult(['result' => ['blocked' => $ids !== [], 'sanction_ids' => $ids]]);
        });
    }
}
