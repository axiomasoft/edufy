<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\ReviewerPrincipalValidator;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\VettingApprovalIntent;
use Government\Domain\Models\VettingCommand;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final readonly class ReviewerAdmission
{
    public function __construct(private ReviewerPrincipalValidator $principals, private MinistryVettingPolicy $policy,
        private AccountReader $accounts, private TenantContext $tenant) {}

    /** Current authorization runs even for retained results, outside any command registry or FSM transaction. */
    public function authorize(OperationRequest $request, #[SensitiveParameter] ?ReviewerActorContext $context): string
    {
        return $this->observe($request, $context)['actor']['account_id'];
    }

    public function observe(OperationRequest $request, #[SensitiveParameter] ?ReviewerActorContext $context): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $started = hrtime(true);
        $wall = microtime(true);
        $date = gmdate('Y-m-d');
        $scope = $request->scope;
        $purpose = $request->operation->id === 'government.vetting.approve' ? 'vetting.approve' : 'vetting.approval_status';
        if ($request->caller->service !== 'identity' || ! $this->tenant->isPlatform() || $context === null
            || $context->government() === null || $request->actorCredential === null
            || ! hash_equals($context->government(), $request->actorCredential)
            || $scope['type'] !== 'government' || $scope['owner'] !== 'government' || $scope['purpose'] !== $purpose || $scope['id'] === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $actor = $this->principals->validate($context);
        $verification = MinistryStaffVerification::query()->where('ministry_id', $scope['id'])->find($request->payload['verification_id']);
        if ($verification === null || ! Ministry::query()->whereKey($verification->ministry_id)->exists()
            || ! in_array($verification->status, ['in_review', 'approved'], true) || ! $verification->prescreen_completed || $verification->basis_file_id === null
            || ! $this->policy->reviewer($actor['account_id'], $verification->attributesToArray())
            || ! $this->accounts->exists($verification->user_id)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($verification->status === 'approved') {
            $s = $request->operation->isCommand() ? $request->operationId : $request->payload['approval_operation_id'];
            $intent = VettingApprovalIntent::query()->where('caller_service', 'identity')->where('operation_id', $s)->first();
            if ($intent === null || $intent->state !== 'approved' || $intent->actor_account_id !== $actor['account_id']
                || $intent->verification_id !== $verification->id || $intent->ministry_id !== $scope['id']
                || ! self::matchesSnapshot($intent->snapshot, self::snapshot($verification), true)
                || ! VettingCommand::query()->where('caller_service', 'identity')->where('operation_id', $s)->where('http_status', 200)->exists()) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        if ($request->operation->isCommand() && $request->expectedRevision !== $verification->basis_revision) {
            throw new WireException(ErrorCode::StaleRevision);
        }

        return ['actor' => $actor, 'snapshot' => self::snapshot($verification),
            'started' => $started, 'wall' => $wall, 'date' => $date];
    }

    /** Only owner-owned fields participate; no client snapshot or latest-version resolution. */
    public static function snapshot(MinistryStaffVerification $verification): array
    {
        return array_intersect_key($verification->attributesToArray(), array_flip([
            'id', 'user_id', 'ministry_id', 'submitted_by', 'status', 'basis_kind', 'basis_reference',
            'basis_file_id', 'basis_revision', 'requested_until', 'position', 'request_id', 'case_id',
            'prescreen_completed', 'prescreen_started_at', 'submitted_at', 'basis_verified_offline',
        ]));
    }

    /**
     * Observation freshness (s): 2 in production. A testing runtime may only widen it via GOVERNMENT_VETTING_FRESHNESS_SECONDS,
     * so owner-runtime suites are not decided by host load; expiry tests in-process keep the production window.
     */
    private static function window(): float
    {
        $override = getenv('GOVERNMENT_VETTING_FRESHNESS_SECONDS');

        return getenv('APP_ENV') === 'testing' && is_string($override) && is_numeric($override) ? max(2.0, (float) $override) : 2.0;
    }

    /** Testing-only injected clock: seconds added to both the monotonic and the wall view of observation age. */
    private static float $testClockOffset = 0.0;

    /** Expiry tests advance the observation clock instead of sleeping past the window (no wall-time budget). */
    public static function advanceTestClock(float $seconds): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new \LogicException('The observation clock is injectable only in testing.');
        }
        self::$testClockOffset = $seconds === 0.0 ? 0.0 : self::$testClockOffset + $seconds;
    }

    public static function fresh(array $observation): void
    {
        $elapsed = (hrtime(true) - $observation['started']) / 1e9 + self::$testClockOffset;
        if ($elapsed < 0 || $elapsed > self::window() || abs((microtime(true) + self::$testClockOffset - $observation['wall']) - $elapsed) > 0.5
            || gmdate('Y-m-d') !== $observation['date'] || time() >= strtotime($observation['actor']['expires_at'])
            || (isset($observation['prepared_expires_at']) && time() >= $observation['prepared_expires_at'])) {
            throw new WireException(ErrorCode::Unavailable);
        }
    }

    public static function matchesSnapshot(array $captured, array $current, bool $approved = false): bool
    {
        if ($approved && ($captured['status'] ?? null) === 'in_review' && ($current['status'] ?? null) === 'approved') {
            $current['status'] = 'in_review';
        }
        ksort($captured);
        ksort($current);

        return $captured === $current;
    }
}
