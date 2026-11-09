<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessNotificationPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;

/**
 * Synthetic witness for P03 (I16, I17) school processes, recipient visibility, and out-of-lock notifications.
 */
final class SyntheticSchoolProcessWitness implements
    SchoolProcessAuthorityPort,
    SchoolProcessNotificationPort,
    SchoolProcessPolicyPort
{
    /** @var array<string, array<string, mixed>> */
    public array $actorGrants = [];

    /** @var array<string, array{allowed: bool, consent_verified: bool, reason: ?string}> */
    public array $recipientVisibility = [];

    public bool $policyAllowed = true;
    public ?string $policyReason = null;

    /** @var list<array<string, mixed>> */
    public array $sentNotifications = [];

    /**
     * @param  list<string>  $actions
     * @param  list<string>  $mergedIds
     */
    public function grantProcessActor(
        string $actorId,
        string $schoolId,
        string $processKind,
        array $actions,
        ?string $canonicalActorId = null,
        array $mergedIds = [],
    ): void {
        $this->actorGrants["{$actorId}:{$schoolId}:{$processKind}"] = [
            'actions' => $actions,
            'canonical_actor_id' => $canonicalActorId ?? $actorId,
            'merged_account_ids' => $mergedIds,
        ];
    }

    public function setRecipientVisibility(
        string $recipientId,
        string $studentId,
        string $schoolId,
        bool $allowed,
        bool $consentVerified = true,
        ?string $reason = null,
    ): void {
        $this->recipientVisibility["{$recipientId}:{$studentId}:{$schoolId}"] = [
            'allowed' => $allowed,
            'consent_verified' => $consentVerified,
            'reason' => $reason,
        ];
    }

    public function authorizeProcessAction(
        string $actorId,
        string $schoolId,
        string $processKind,
        string $action,
        array $scope,
        array $credentialEnvelope = [],
    ): array {
        $grant = $this->actorGrants["{$actorId}:{$schoolId}:{$processKind}"] ?? null;
        if ($grant === null || ! in_array($action, $grant['actions'], true)) {
            return [
                'allowed' => false,
                'reason' => "process_action_denied:{$processKind}:{$action}",
                'canonical_actor_id' => $actorId,
                'merged_account_ids' => [],
                'roles' => [],
                'assignment_revision' => 1,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'canonical_actor_id' => $grant['canonical_actor_id'],
            'merged_account_ids' => $grant['merged_account_ids'],
            'roles' => ['homeroom'],
            'assignment_revision' => 1,
        ];
    }

    public function authorizeRecipientVisibility(
        string $recipientId,
        string $studentId,
        string $schoolId,
        string $purpose,
    ): array {
        $vis = $this->recipientVisibility["{$recipientId}:{$studentId}:{$schoolId}"] ?? null;
        if ($vis === null || ! $vis['allowed']) {
            return [
                'allowed' => false,
                'reason' => $vis['reason'] ?? 'guardian_visibility_revoked_or_missing',
                'visibility_revision' => 1,
                'consent_verified' => false,
            ];
        }

        return [
            'allowed' => true,
            'reason' => $vis['reason'],
            'visibility_revision' => 1,
            'consent_verified' => $vis['consent_verified'],
        ];
    }

    public function validateProcessPolicy(
        string $schoolId,
        string $processKind,
        string $templateKey,
        int $templateVersion,
        string $purpose,
        array $audienceScope,
    ): array {
        return [
            'allowed' => $this->policyAllowed,
            'reason' => $this->policyReason,
            'template_sha256' => hash('sha256', "{$processKind}:{$templateKey}:v{$templateVersion}"),
            'preview_ttl_seconds' => 300,
            'hold_active' => false,
        ];
    }

    public function dispatchProcessNotification(
        string $schoolId,
        string $processId,
        string $recipientId,
        string $kind,
        string $idempotencyKey,
        string $operationId,
        array $payload,
    ): array {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('notification_dispatch_inside_sql_transaction_detected');
        }

        $this->sentNotifications[] = [
            'school_id' => $schoolId,
            'process_id' => $processId,
            'recipient_id' => $recipientId,
            'kind' => $kind,
            'idempotency_key' => $idempotencyKey,
            'operation_id' => $operationId,
            'payload' => $payload,
        ];

        return ['dispatched' => true, 'delivery_ref' => "deliv:{$idempotencyKey}"];
    }
}
