<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Application\Ports\Identity\AccountReader;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Identity\ReviewerPrincipalValidator;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final readonly class ReviewerAdmission
{
    public function __construct(private ReviewerPrincipalValidator $principals, private MinistryVettingPolicy $policy,
        private AccountReader $accounts, private TenantContext $tenant) {}

    /** Current authorization runs even for retained results, outside any command registry or FSM transaction. */
    public function authorize(OperationRequest $request, #[SensitiveParameter] ?ReviewerActorContext $context): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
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
            || $verification->status !== 'in_review' || ! $verification->prescreen_completed || $verification->basis_file_id === null
            || ! $this->policy->reviewer($actor['account_id'], $verification->attributesToArray())
            || ! $this->accounts->exists($verification->user_id)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->operation->isCommand() && $request->expectedRevision !== $verification->basis_revision) {
            throw new WireException(ErrorCode::StaleRevision);
        }

        return $actor['account_id'];
    }
}
