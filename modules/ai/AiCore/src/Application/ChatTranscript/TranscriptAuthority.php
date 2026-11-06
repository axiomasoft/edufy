<?php

declare(strict_types=1);

namespace AiCore\Application\ChatTranscript;

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Owns current host facts for a private transcript; PLAN2 owns all runtime/session/delivery state. */
final readonly class TranscriptAuthority
{
    public const string DISCLOSURE = 'ai.disclosure.assistant-label.v1';

    public const array PURPOSES = ['chatom.bind', 'chatom.intake', 'chatom.delivery', 'chatom.display'];

    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships,
        private ConsentService $consents, private ?WireClient $identity, private ?WireClient $community) {}

    /** @return array<string, mixed> */
    public function current(string $channel, string $account, string $purpose, ?string $credential): array
    {
        $scope = $this->tenant->key();
        $assistant = config('aicore.chatom.assistant_ref');

        if (config('aicore.chatom.enabled') !== true || DB::transactionLevel() !== 0 || $scope->type !== 'school'
            || $scope->id === null || ! Str::isUuid($channel) || ! Str::isUuid($account)
            || ! in_array($purpose, self::PURPOSES, true) || ! is_string($assistant)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,159}$/D', $assistant) !== 1
            || $this->identity === null || $this->community === null) {
            throw new CapabilityUnavailable('ai.chat_transcript.authority', 'ai', 'transcript_composition_required');
        }

        if ($purpose === 'chatom.bind') {
            if ($credential === null || $credential === '') {
                throw new WireException(ErrorCode::Unauthenticated);
            }
            $authenticated = $this->identity->call('identity.principals.validate', ['audience' => 'community'], new CallContext(
                operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential,
            ));
            $data = $authenticated->data;
            $facts = is_array($data) ? ($data['result'] ?? null) : null;

            if (! $authenticated->ok() || $authenticated->pending() || ! is_array($facts) || ($facts['account_id'] ?? null) !== $account) {
                throw new WireException(ErrorCode::Forbidden, [['pointer' => '/actor_credential', 'reason' => 'ai.transcript.subject_not_principal']]);
            }
        }
        $resolved = $this->identity->call('identity.principal.resolve', ['account_ids' => [$account]], new CallContext(
            operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
            scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve'],
        ));
        $data = $resolved->data;
        $result = is_array($data) ? ($data['result'] ?? null) : null;
        $accounts = is_array($result) ? ($result['accounts'] ?? null) : null;
        $principal = is_array($accounts) && count($accounts) === 1 ? ($accounts[0] ?? null) : null;

        if (! $resolved->ok() || $resolved->pending() || ! is_array($principal) || ($principal['account_id'] ?? null) !== $account
            || ($principal['canonical_id'] ?? null) !== $account || ($principal['exists'] ?? null) !== true
            || ($principal['status'] ?? null) !== 'active' || ($principal['writable'] ?? null) !== true
            || ! $this->memberships->inSchool(userId: $account, schoolId: $scope->id)->student) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/subject_ref', 'reason' => 'ai.transcript.current_student_required']]);
        }
        $consent = $this->consents->current(studentId: $account, type: 'personal_data', scope: ConsentScope::School, schoolId: $scope->id);

        if ($consent === null || ! $consent->granted || $consent->studentId !== $account || $consent->schoolId !== $scope->id) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/subject_ref', 'reason' => 'ai.transcript.current_consent_required']]);
        }
        $channelGrant = $this->community->call('community.visibility.check', ['object_type' => 'messenger_channel',
            'object_id' => $channel, 'account_id' => $account, 'assistant_ref' => $assistant], new CallContext(
                operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'school', 'owner' => 'community', 'id' => $scope->id,
                    'purpose' => 'chat_transcript.'.substr($purpose, strlen('chatom.'))],
            ));
        $data = $channelGrant->data;
        $grant = is_array($data) ? ($data['result'] ?? null) : null;

        if (! $channelGrant->ok() || $channelGrant->pending() || ! is_array($grant) || ($grant['visible'] ?? null) !== true
            || ! is_int($grant['revision'] ?? null) || $grant['revision'] < 1) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/channel_ref', 'reason' => 'ai.transcript.private_channel_required']]);
        }
        $revision = hash('sha256', json_encode(['ai.chat_transcript.v1', $scope->id, $account, $channel, $assistant,
            $consent->id, $consent->policyVersion, self::DISCLOSURE], JSON_THROW_ON_ERROR));
        $authorization = hash('sha256', json_encode(['ai.chat_transcript.authority.v1', $revision, $purpose, $grant['revision']], JSON_THROW_ON_ERROR));

        return ['version' => 1, 'tenant' => 'school:'.$scope->id, 'channel_ref' => $channel, 'subject_ref' => $account,
            'assistant_ref' => $assistant, 'session_ref' => 'edufy:chatom:channel:'.$channel,
            'policy_revision' => 'ai-v1:'.$revision, 'authorization_ref' => 'ai:chat-transcript:'.$authorization,
            'consent_ref' => 'identity:consent:'.$consent->id, 'disclosure_required' => true,
            'disclosure_policy_ref' => self::DISCLOSURE];
    }
}
