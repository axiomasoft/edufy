<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Ai;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Ai\TranscriptAuthority;

final readonly class HttpTranscriptAuthority implements TranscriptAuthority
{
    public function __construct(private TenantContext $tenant) {}

    public function current(string $channel, string $account, string $purpose, ?string $credential = null): array
    {
        $scope = $this->tenant->key();
        $url = config('messenger.ai.url');
        $secret = config('messenger.ai.credential');

        if (DB::transactionLevel() !== 0 || $scope->type !== 'school' || $scope->id === null
            || ! in_array($purpose, ['bind', 'intake', 'delivery', 'display'], true)
            || ! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw new CapabilityUnavailable('community.chatom.transcript', 'ai', 'transcript_composition_required');
        }
        $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('community', 'ai', $url, $secret, app()->environment('testing')));
        $response = $wire->call('ai.chat_transcript.authority', ['channel_ref' => $channel, 'subject_ref' => $account,
            'purpose' => 'chatom.'.$purpose], new CallContext(
                operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'school', 'owner' => 'ai', 'id' => $scope->id, 'purpose' => 'chat_transcript.authority'],
                actorCredential: $credential,
            ));
        $data = $response->data;
        $facts = is_array($data) ? ($data['result'] ?? null) : null;

        if (! $response->ok() || $response->pending() || ! is_array($facts) || ($facts['version'] ?? null) !== 1
            || ($facts['tenant'] ?? null) !== 'school:'.$scope->id || ($facts['channel_ref'] ?? null) !== $channel
            || ($facts['subject_ref'] ?? null) !== $account || ($facts['session_ref'] ?? null) !== 'edufy:chatom:channel:'.$channel
            || ($facts['disclosure_required'] ?? null) !== true
            || ($facts['disclosure_policy_ref'] ?? null) !== 'ai.disclosure.assistant-label.v1'
            || ! is_string($facts['assistant_ref'] ?? null) || ! is_string($facts['policy_revision'] ?? null)
            || ! is_string($facts['authorization_ref'] ?? null) || ! is_string($facts['consent_ref'] ?? null)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_AUTHORITY_UNAVAILABLE');
        }

        return ['version' => 1, 'tenant' => 'school:'.$scope->id, 'channel_ref' => $channel, 'subject_ref' => $account,
            'assistant_ref' => $facts['assistant_ref'], 'session_ref' => 'edufy:chatom:channel:'.$channel,
            'policy_revision' => $facts['policy_revision'], 'authorization_ref' => $facts['authorization_ref'],
            'consent_ref' => $facts['consent_ref'], 'disclosure_required' => true,
            'disclosure_policy_ref' => 'ai.disclosure.assistant-label.v1'];
    }
}
