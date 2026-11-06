<?php

declare(strict_types=1);

namespace ContentStudio\Presentation\Internal;

use ContentStudio\Application\Knowledge\ReadKbPassage;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

final readonly class KbPassageHandler
{
    public function __construct(private TenantContext $tenant, private ReadKbPassage $passages) {}

    public function read(OperationRequest $request): HandlerResult
    {
        if ($request->caller->service !== 'ai' || $request->scope['owner'] !== 'content'
            || $request->scope['type'] !== 'school' || $request->scope['purpose'] !== 'passages.read'
            || $request->actorCredential === null || ! is_string($request->scope['id'])
            || ! Str::isUuid($request->scope['id']) || ($request->payload['purpose'] ?? null) !== 'lesson.read') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $p = $request->payload;
        foreach (['actor_id', 'learner_id', 'class_id', 'topic_id', 'entry_id'] as $key) {
            if (! is_string($p[$key] ?? null) || ! Str::isUuid($p[$key])) {
                throw new WireException(ErrorCode::Invalid);
            }
        }
        if (! is_int($p['section_index'] ?? null) || ! is_int($p['requested_revision'] ?? null)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->tenant->runFor(new TenantKey('school', $request->scope['id']), fn (): HandlerResult => new HandlerResult([
            'result' => $this->passages->read($p['actor_id'], $p['learner_id'], $p['class_id'], $p['topic_id'],
                $p['entry_id'], $p['section_index'], $p['requested_revision'], $request->actorCredential),
        ]));
    }
}
