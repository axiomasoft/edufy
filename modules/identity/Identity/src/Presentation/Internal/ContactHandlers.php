<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Application\Contacts\ResolveContacts;

/** Owner handler for identity.contacts.resolve. The answer is a canonical in-app contact, not a profile. */
final readonly class ContactHandlers
{
    public function __construct(private ResolveContacts $contacts) {}

    public function resolve(OperationRequest $request): HandlerResult
    {
        // Platform facts only: a foreign or school envelope is refused before any read (precheck R2).
        if (($request->scope['owner'] ?? null) !== 'identity' || ($request->scope['type'] ?? null) !== 'platform' || ($request->scope['id'] ?? null) !== null) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'identity.platform_scope_required']]);
        }
        $ids = $request->payload['account_ids'] ?? [];

        return new HandlerResult(['result' => $this->contacts->execute(is_array($ids) ? $ids : [])]);
    }
}
