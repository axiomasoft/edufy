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
        // The envelope must address identity itself (precheck R2); platform or school tenancy as the contract leaves it.
        if (($request->scope['owner'] ?? null) !== 'identity') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope/owner', 'reason' => 'identity.owner_scope_required']]);
        }
        $ids = $request->payload['account_ids'] ?? [];

        return new HandlerResult(['result' => $this->contacts->execute(is_array($ids) ? $ids : [])]);
    }
}
