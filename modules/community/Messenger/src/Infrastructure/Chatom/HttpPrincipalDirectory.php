<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Every resolution validates with Identity. An audience credential grants no School permissions. */
final readonly class HttpPrincipalDirectory implements PrincipalDirectory
{
    public function __construct(private PrincipalClient $principals, private WireClient $wire) {}

    /** Admission needs current target facts even for an unchanged native membership. */
    public function assertWritableAccount(string $accountId): void
    {
        if (! Str::isUuid($accountId)) {
            throw new AuthorizationException('MESSENGER_TARGET_UNAVAILABLE');
        }

        if (DB::transactionLevel() !== 0) {
            throw new CapabilityUnavailable('community.chatom.member_admission', 'identity', 'identity_preflight_required');
        }
        // The ordinary request-scoped IdentityPrincipals cache can retain an earlier
        // answer on a warm port. Admission always asks the existing owner contract.
        $reply = $this->wire->call('identity.principal.resolve', ['account_ids' => [$accountId]], new CallContext(
            CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve'],
        ));
        $data = $reply->data;
        $result = is_array($data) ? ($data['result'] ?? null) : null;
        $accounts = is_array($result) ? ($result['accounts'] ?? null) : null;
        $account = is_array($accounts) && count($accounts) === 1 ? ($accounts[0] ?? null) : null;

        if (! $reply->ok() || $reply->pending() || ! is_array($account) || ($account['account_id'] ?? null) !== $accountId) {
            throw new CapabilityUnavailable('community.chatom.member_admission', 'identity', 'identity_unavailable_or_invalid');
        }

        if (($account['exists'] ?? null) !== true || ($account['status'] ?? null) !== 'active'
            || ($account['writable'] ?? null) !== true || ($account['canonical_id'] ?? null) !== $accountId) {
            throw new AuthorizationException('MESSENGER_TARGET_UNAVAILABLE');
        }
    }

    public function validate(string $actorCredential, string $audience): ?array
    {
        $call = $this->principals->validate($audience, new CallContext(
            CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.validate'],
            actorCredential: $actorCredential,
        ));

        if ($call->unreachable) {
            throw new CapabilityUnavailable('identity.principal.validate', 'identity', 'identity_unreachable');
        }

        if ($call->denied()) {
            return null;
        }
        $facts = $call->facts;

        if (! is_array($facts) || ! is_string($facts['account_id'] ?? null) || ! Str::isUuid($facts['account_id'])
            || ! is_int($facts['session_revision'] ?? null) || $facts['session_revision'] < 0
            || ! is_int($facts['principal_revision'] ?? null) || $facts['principal_revision'] < 0
            || ! is_string($facts['expires_at'] ?? null)) {
            throw new CapabilityUnavailable('identity.principal.validate', 'identity', 'identity_invalid_response');
        }

        return ['account_id' => $facts['account_id'], 'audience' => $audience,
            'session_revision' => $facts['session_revision'], 'principal_revision' => $facts['principal_revision'],
            'expires_at' => $facts['expires_at']];
    }
}
