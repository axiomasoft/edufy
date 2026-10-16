<?php

declare(strict_types=1);

namespace Files\Infrastructure\Clients;

use Edufy\Wire\Client\CallContext;
use Files\Application\Permissions\ObjectPermission;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Object permission is an existing visibility.check. C1.2: Files resolves the account itself (CanonicalActor) and sends
 * account_id plus the owner scope id (school, and since C2.2 government: the file's school); no credential is forwarded to the owner. visible=false, a revision mismatch, an unbound owner,
 * or any wire error denies. visibility.check is a query, so the expected revision is compared to the returned revision.
 */
final readonly class HttpObjectPermission implements ObjectPermission
{
    /** @var array<string, string> */
    private const array OPERATIONS = [
        'school' => 'school.visibility.check',
        'academy' => 'academy.visibility.check',
        'content' => 'content.visibility.check',
        'government' => 'government.visibility.check',
    ];

    public function __construct(private WireCaller $wire) {}

    public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool
    {
        if ($ownerService === 'government' && $objectType === 'contingent_export') {
            // File-level callers must supply an exact binding, constructed from a Files-owned immutable version.
            if (! preg_match('/^(attach_file\.attach|downloads\.authorize)\.file_[0-9a-f]{32}\.sha256_[0-9a-f]{64}$/D', $purpose)
                || DB::transactionLevel() !== 0) {
                return false;
            }
        }
        $operation = self::OPERATIONS[$ownerService] ?? null;
        if ($operation === null) {
            return false;
        }
        $client = $this->wire->client($ownerService);
        if ($client === null || $accountId === null || $accountId === '' || (in_array($ownerService, ['school', 'government'], true) && ($scopeId === null || $scopeId === ''))) {
            return false;
        }
        try {
            $result = $client->call($operation, [
                'object_type' => $objectType,
                'object_id' => $objectId,
                'account_id' => $accountId,
            ], new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: ['type' => $ownerService, 'owner' => $ownerService, 'id' => $scopeId, 'purpose' => $purpose],
            ));
        } catch (Throwable) {
            return false;
        }
        if (! $result->ok() || ! is_array($result->data)) {
            return false;
        }
        $body = $result->data['result'] ?? null;
        if (! is_array($body) || ($body['visible'] ?? null) !== true) {
            return false;
        }
        if ($expectedRevision !== null && ($body['revision'] ?? null) !== $expectedRevision) {
            return false;
        }

        return true;
    }
}
