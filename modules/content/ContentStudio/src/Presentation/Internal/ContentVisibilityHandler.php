<?php

declare(strict_types=1);

namespace ContentStudio\Presentation\Internal;

use ContentStudio\Application\ChatTranscript\ContentVisibility;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

final readonly class ContentVisibilityHandler
{
    public function __construct(private TenantContext $tenant, private ContentVisibility $visibility) {}

    public function read(OperationRequest $request): HandlerResult
    {
        if ($request->caller->service !== 'community' || $request->scope['owner'] !== 'content'
            || $request->scope['type'] !== 'school' || $request->scope['purpose'] !== 'visibility.check'
            || ($request->payload['object_type'] ?? null) !== 'kb_entry' || $request->actorCredential === null
            || ! is_string($request->scope['id']) || ! Str::isUuid($request->scope['id'])) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $p = $request->payload;
        foreach (['account_id', 'learner_id', 'class_id', 'object_id', 'purpose'] as $key) {
            if (! is_string($p[$key] ?? null)) {
                throw new WireException(ErrorCode::Invalid);
            }
        }

        if (! is_int($p['section_index'] ?? null) || ! array_key_exists('requested_revision', $p)
            || ($p['requested_revision'] !== null && ! is_int($p['requested_revision']))) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->tenant->runFor(new TenantKey('school', $request->scope['id']), fn (): HandlerResult => new HandlerResult([
            'result' => $this->visibility->read($p['account_id'], $p['learner_id'], $p['class_id'],
                $p['object_id'], $p['section_index'], $p['requested_revision'], $p['purpose'], $request->actorCredential),
        ]));
    }
}
