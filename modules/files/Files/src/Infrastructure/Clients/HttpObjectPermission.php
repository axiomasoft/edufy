<?php

declare(strict_types=1);

namespace Files\Infrastructure\Clients;

use Edufy\Wire\Client\CallContext;
use Files\Application\Permissions\ObjectPermission;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Object permission is an existing visibility.check. Files resolves the account itself (CanonicalActor) and sends
 * account_id plus the owner scope id (school, and for government: the file's school); no credential is forwarded to the owner. visible=false, a revision mismatch, an unbound owner,
 * or any wire error denies. visibility.check is a query, so the expected revision is compared to the returned revision.
 * The purpose always travels in the scope, so the owner decides view, attach and publish separately; the expected
 * revision is never sent to the owner.
 *
 * The school Clubs verification object (exact discriminator ObjectPermission::CLUB_VERIFICATION) also exists for platform clubs, whose
 * file and object have no school: for that type alone an absent scope id is sent as the platform scope. Every other
 * school object still requires a school scope id. The owner revision of that type must be present as an integer.
 */
final readonly class HttpObjectPermission implements ObjectPermission
{
    /** @var array<string, string> */
    private const array OPERATIONS = [
        'school' => 'school.visibility.check',
        'content' => 'content.visibility.check',
        'government' => 'government.visibility.check',
        'community' => 'community.visibility.check',
    ];

    public function __construct(private WireCaller $wire) {}

    public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool
    {
        if ($ownerService === 'community' && ($objectType !== ObjectPermission::MESSENGER_MESSAGE
            || $expectedRevision === null || $expectedRevision < 1)) {
            return false;
        }

        if ($ownerService === 'government' && $objectType === 'contingent_export') {
            // File-level callers must supply an exact binding, constructed from a Files-owned immutable version.
            if (preg_match('/^(attach_file\.attach|downloads\.authorize)\.file_[0-9a-f]{32}\.sha256_[0-9a-f]{64}$/D', $purpose) !== 1
                || DB::transactionLevel() !== 0) {
                return false;
            }
        }
        $operation = self::OPERATIONS[$ownerService] ?? null;

        if ($operation === null) {
            return false;
        }
        $client = $this->wire->client($ownerService);
        $club = $ownerService === 'school' && $objectType === ObjectPermission::CLUB_VERIFICATION;
        $platform = $club && ($scopeId === null || $scopeId === '');

        if ($client === null || $accountId === null || $accountId === '' || (! $platform && in_array($ownerService, ['school', 'government', 'community'], true) && ($scopeId === null || $scopeId === ''))) {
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
                scope: $platform
                    ? ['type' => 'platform', 'owner' => $ownerService, 'id' => null, 'purpose' => $purpose]
                    : ['type' => $ownerService === 'community' ? 'school' : $ownerService, 'owner' => $ownerService, 'id' => $scopeId, 'purpose' => $purpose],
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

        if ($club && ! is_int($body['revision'] ?? null)) {
            return false;
        }

        if ($expectedRevision !== null && ($body['revision'] ?? null) !== $expectedRevision) {
            return false;
        }

        return true;
    }
}
