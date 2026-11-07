<?php

declare(strict_types=1);

namespace Moderation\Tests\Support;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Ports\HeldReview\HeldReviewAuthorityPort;
use Moderation\Application\Ports\HeldReview\HeldReviewObjectObserverPort;
use Moderation\Application\Ports\HeldReview\HeldReviewPostApprovalRevokePort;
use SensitiveParameter;

/**
 * SYNTHETIC test witness for external `azguard` + Identity H02 held-review human authority.
 * Never bound in production; used strictly to exercise Moderation H02 gates M0–M7.
 */
final class SyntheticAzguardHeldReviewAuthority implements HeldReviewAuthorityPort
{
    public const string WITNESS_KIND = 'SYNTHETIC';

    /**
     * @var array<string, array{
     *   actor_id: string,
     *   audience: string,
     *   actions: list<string>,
     *   owner: string,
     *   object_type: string,
     *   school_id: string|null,
     *   expires_at: CarbonImmutable,
     *   policy_version: string,
     *   grant_version: string,
     *   assignment_ref: string|null,
     *   substituted_role: string|null,
     *   account_active: bool
     * }>
     */
    private array $credentials = [];

    public int $observations = 0;

    /**
     * @param  list<string>  $actions
     */
    public function issueCredential(
        #[SensitiveParameter] string $credential,
        string $actorId,
        array $actions,
        string $owner = 'community',
        string $objectType = 'message',
        ?string $schoolId = null,
        string $audience = 'moderation',
        ?CarbonImmutable $expiresAt = null,
        string $policyVersion = 'h02-policy-v1',
        string $grantVersion = 'grant-v1',
        ?string $assignmentRef = 'azguard:h02-assignment:1',
        ?string $substitutedRole = null,
        bool $accountActive = true,
    ): void {
        $this->credentials[$credential] = [
            'actor_id' => strtolower($actorId),
            'audience' => $audience,
            'actions' => $actions,
            'owner' => $owner,
            'object_type' => $objectType,
            'school_id' => $schoolId !== null ? strtolower($schoolId) : null,
            'expires_at' => $expiresAt ?? CarbonImmutable::now('UTC')->addMinutes(15),
            'policy_version' => $policyVersion,
            'grant_version' => $grantVersion,
            'assignment_ref' => $assignmentRef,
            'substituted_role' => $substitutedRole,
            'account_active' => $accountActive,
        ];
    }

    public function revokeCredential(#[SensitiveParameter] string $credential): void
    {
        unset($this->credentials[$credential]);
    }

    public function bumpGrantVersion(#[SensitiveParameter] string $credential, string $newGrantVersion): void
    {
        if (isset($this->credentials[$credential])) {
            $this->credentials[$credential]['grant_version'] = $newGrantVersion;
        }
    }

    public function observeReviewerAuthority(
        #[SensitiveParameter] string $credential,
        string $action,
        array $targetTuple,
        ?CarbonImmutable $at = null,
    ): array {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('SYNTHETIC azguard witness refused authority observation inside an active SQL transaction.');
        }

        $this->observations++;
        $now = $at ?? CarbonImmutable::now('UTC');

        if (! isset($this->credentials[$credential])) {
            throw new BoundaryRejected(BoundaryRejected::UNAUTHENTICATED, '/credential', 'Unknown or revoked reviewer credential.');
        }

        $entry = $this->credentials[$credential];
        if (! $entry['account_active']) {
            throw new BoundaryRejected(BoundaryRejected::UNAUTHENTICATED, '/credential', 'Reviewer account is blocked, deleted, or merged.');
        }

        if ($entry['audience'] !== 'moderation') {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/credential/audience', 'Credential audience must be moderation.');
        }

        if (! $now->lt($entry['expires_at'])) {
            throw new BoundaryRejected(BoundaryRejected::UNAUTHENTICATED, '/credential/exp', 'Credential expired at observation instant.');
        }

        if ($entry['substituted_role'] !== null) {
            throw new BoundaryRejected(
                BoundaryRejected::FORBIDDEN,
                '/authority/grant',
                "Substituted grant [{$entry['substituted_role']}] is not valid for H02 held-review.",
            );
        }

        if ($entry['assignment_ref'] === null || trim($entry['assignment_ref']) === '') {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/authority/assignment', 'Missing H02 held-review assignment.');
        }

        if (! in_array($action, $entry['actions'], true)) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/authority/action', "Reviewer lacks [{$action}] permission.");
        }

        if (
            $entry['owner'] !== ($targetTuple['owner'] ?? null)
            || $entry['object_type'] !== ($targetTuple['object_type'] ?? null)
            || $entry['school_id'] !== ($targetTuple['school_id'] ?? null)
        ) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/authority/scope', 'Reviewer scope or object family does not match target.');
        }

        return [
            'actor_id' => $entry['actor_id'],
            'authority_issuer' => 'azguard.synthetic',
            'authority_policy_version' => $entry['policy_version'],
            'authority_grant_version' => $entry['grant_version'],
            'authority_assignment_ref' => $entry['assignment_ref'],
            'authority_receipt_ref' => 'azguard:synthetic-receipt:'.$entry['actor_id'].':'.$action.':'.$this->observations,
            'observed_at' => $now,
            'expires_at' => $entry['expires_at'],
        ];
    }
}

/**
 * SYNTHETIC test witness for M4 object-owning service current-basis observation.
 */
final class SyntheticOwnerHeldReviewObjectObserver implements HeldReviewObjectObserverPort
{
    public const string WITNESS_KIND = 'SYNTHETIC';

    /** @var array<string, array{owner:string,object_type:string,object_id:string,object_revision:int,content_hash:string,school_id:string|null,awaiting_held_resolution:bool}> */
    private array $objects = [];

    public int $calls = 0;

    public function registerObject(
        string $owner,
        string $objectType,
        string $objectId,
        int $objectRevision,
        string $contentHash,
        ?string $schoolId,
        bool $awaitingHeldResolution = true,
    ): void {
        $key = "{$owner}:{$objectType}:{$objectId}";
        $this->objects[$key] = [
            'owner' => $owner,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'object_revision' => $objectRevision,
            'content_hash' => strtolower($contentHash),
            'school_id' => $schoolId !== null ? strtolower($schoolId) : null,
            'awaiting_held_resolution' => $awaitingHeldResolution,
        ];
    }

    public function observeCurrentObject(
        string $owner,
        string $objectType,
        string $objectId,
        ?string $schoolId,
    ): array {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('SYNTHETIC object observer refused call inside an active SQL transaction.');
        }

        $this->calls++;
        $key = "{$owner}:{$objectType}:{$objectId}";
        if (! isset($this->objects[$key])) {
            throw new BoundaryRejected(BoundaryRejected::NOT_FOUND, '/target/object_id', 'Target object not found at owner.');
        }

        return $this->objects[$key];
    }
}
