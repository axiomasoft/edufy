<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use Carbon\CarbonImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class PlatformSubjectErasureAuthorizer
{
    public function __construct(private ?WireClient $platform) {}

    public function authorize(string $requestId, string $subjectUserId, string $scopeKind = 'all_spaces'): SubjectErasureAuthorizationDecision
    {
        if (! in_array($scopeKind, ChatomSubjectErasureOrchestrator::ALLOWED_SCOPES, true)) {
            return new SubjectErasureAuthorizationDecision(false, false, 'erasure_invalid_scope', null);
        }
        if (! Str::isUuid($requestId) || ! Str::isUuid($subjectUserId)) {
            return new SubjectErasureAuthorizationDecision(false, false, 'erasure_invalid_order', null);
        }
        if ($this->platform === null) {
            return new SubjectErasureAuthorizationDecision(false, false, 'platform_subject_erasure_authority_unavailable', null);
        }
        if (DB::transactionLevel() !== 0) {
            return new SubjectErasureAuthorizationDecision(false, false, 'erasure_requires_no_transaction', null);
        }

        $reply = $this->platform->call('platform.subject_erasure.authorize', [
            'request_id' => $requestId,
            'subject_user_id' => $subjectUserId,
            'scope' => $scopeKind,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform',
            'owner' => 'platform',
            'id' => null,
            'purpose' => 'subject_erasure.authorize',
        ]));
        $result = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;
        if (! $reply->ok() || $reply->pending() || ! is_array($result)) {
            return new SubjectErasureAuthorizationDecision(false, false, 'platform_subject_erasure_authority_unavailable', null);
        }

        if ($result['scope'] !== $scopeKind || $result['request_id'] !== $requestId || $result['subject_user_id'] !== $subjectUserId) {
            return new SubjectErasureAuthorizationDecision(false, false, 'subject_erasure_order_mismatch', null);
        }

        $held = $result['held'] || $result['holds'] !== [];
        if ($held) {
            return new SubjectErasureAuthorizationDecision($result['authorized'], true, 'legal_hold_active', $result['authorization_id'], $result['holds']);
        }
        if (! $result['authorized']) {
            return new SubjectErasureAuthorizationDecision(false, false, $result['denial_reason'] ?? 'subject_erasure_denied', null);
        }
        $expiresAt = CarbonImmutable::parse($result['expires_at']);
        if ($result['authorization_id'] === null || $expiresAt->lessThanOrEqualTo(now())) {
            return new SubjectErasureAuthorizationDecision(false, false, 'subject_erasure_invalid_authorization', null);
        }

        return new SubjectErasureAuthorizationDecision(true, false, null, $result['authorization_id'], expiresAt: $expiresAt);
    }
}
