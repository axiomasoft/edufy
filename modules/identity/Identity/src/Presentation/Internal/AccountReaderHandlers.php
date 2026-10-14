<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Identity\Contracts\AccountReader;
use Identity\Contracts\PlatformAdministratorDirectory;
use Illuminate\Support\Str;

/**
 * C2.1: owner handlers for identity.account_reader.* and identity.platform_administrator_directory.administrator_ids
 * (contract since B2.1, first consumer Government vetting). Ids and booleans only, no profile fields.
 */
final readonly class AccountReaderHandlers
{
    public function __construct(private AccountReader $accounts, private PlatformAdministratorDirectory $administrators) {}

    public function exists(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => self::uuid($request) !== null && $this->accounts->exists((string) self::uuid($request))]);
    }

    public function isPlatformAdministrator(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => self::uuid($request) !== null && $this->accounts->isPlatformAdministrator((string) self::uuid($request))]);
    }

    public function notificationRecipientIds(OperationRequest $request): HandlerResult
    {
        $ids = $request->payload['user_ids'];

        return new HandlerResult(['result' => array_values($this->accounts->notificationRecipientIds(array_values(array_filter(is_array($ids) ? $ids : [], static fn (mixed $id): bool => is_string($id) && Str::isUuid($id)))))]);
    }

    public function administratorIds(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => array_values($this->administrators->administratorIds())]);
    }

    /** The schema only types user_id as a string; a non-uuid id is simply an unknown account. */
    private static function uuid(OperationRequest $request): ?string
    {
        $id = $request->payload['user_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }
}
