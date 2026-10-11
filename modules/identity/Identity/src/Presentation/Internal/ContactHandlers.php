<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Identity\Application\Contacts\ResolveContacts;

/** Owner handler for identity.contacts.resolve. The answer is a canonical in-app contact, not a profile. */
final readonly class ContactHandlers
{
    public function __construct(private ResolveContacts $contacts) {}

    public function resolve(OperationRequest $request): HandlerResult
    {
        $ids = $request->payload['account_ids'] ?? [];

        return new HandlerResult(['result' => $this->contacts->execute(is_array($ids) ? $ids : [])]);
    }
}
