<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\ChatTranscript\TranscriptAuthority;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

final readonly class TranscriptAuthorityHandler
{
    public function __construct(private TenantContext $tenant, private TranscriptAuthority $authority) {}

    public function read(OperationRequest $request): HandlerResult
    {
        if ($request->caller->service !== 'community' || $request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $key = RunScope::key($request);
        $channel = $request->payload['channel_ref'] ?? null;
        $account = $request->payload['subject_ref'] ?? null;
        $purpose = $request->payload['purpose'] ?? null;

        if (! is_string($channel) || ! is_string($account) || ! is_string($purpose)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->tenant->runFor($key, fn (): HandlerResult => new HandlerResult(['result' => $this->authority->current(
            channel: $channel, account: $account, purpose: $purpose, credential: $request->actorCredential,
        )]));
    }
}
