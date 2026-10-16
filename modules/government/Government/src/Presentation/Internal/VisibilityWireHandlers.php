<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Application\Reporting\ContingentExportPublisher;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\GovContingentExport;
use Government\Domain\Models\MinistryStaffVerification;

/**
 * C2.2: government.visibility.check (consumer: files). Files asks before every attach and download of a Government
 * object's file; the answer is decided now. contingent_export: the school is still under the export's ministry and
 * the account holds the ministry export permission. Vetting prepare uses a ministry id instead: only the current
 * non-candidate platform reviewer may prepare a documentary basis that is ready for review. No other file action
 * on a verification is authorized by that prepare check.
 */
final readonly class VisibilityWireHandlers
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private ContingentExportPublisher $exports,
        private MinistryVettingPolicy $vetting,
        private TenantContext $tenant,
    ) {}

    public function check(OperationRequest $request): HandlerResult
    {
        if ($request->payload['object_type'] === 'ministry_staff_verification') {
            return $this->vettingPrepare($request);
        }
        $schoolId = $request->scope['id'] ?? null;
        if ($request->scope['type'] !== 'government' || ! is_string($schoolId) || preg_match(self::UUID, $schoolId) !== 1) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'government.school_scope_required']]);
        }
        $visible = false;
        // Existing scope.purpose carries the exact immutable file binding; no frozen payload fields are added.
        if ($request->caller->service === 'files' && $request->scope['owner'] === 'government'
            && $request->payload['object_type'] === GovContingentExport::OBJECT_TYPE
            && preg_match('/^(attach_file\.attach|downloads\.authorize)\.file_([0-9a-f]{32})\.sha256_([0-9a-f]{64})$/D', $request->scope['purpose'], $parts) === 1) {
            $h = $parts[2];
            $file = substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
            $args = [$schoolId, $request->payload['object_id'], $request->payload['account_id'], $file, $parts[3]];
            $visible = $parts[1] === 'attach_file.attach' ? $this->exports->mayBind(...$args) : $this->exports->mayDownload(...$args);
        }

        return new HandlerResult(['result' => ['visible' => $visible, 'revision' => 1]]);
    }

    private function vettingPrepare(OperationRequest $request): HandlerResult
    {
        $scope = $request->scope;
        $ministryId = $scope['id'] ?? null;
        if ($request->caller->service !== 'files' || $scope['owner'] !== 'government' || $scope['type'] !== 'government'
            || $scope['purpose'] !== 'attachments.prepare' || ! is_string($ministryId) || preg_match(self::UUID, $ministryId) !== 1) {
            return new HandlerResult(['result' => ['visible' => false, 'revision' => 0]]);
        }

        return $this->tenant->runFor(TenantKey::platform(), function () use ($request, $ministryId): HandlerResult {
            $verification = MinistryStaffVerification::query()->where('ministry_id', $ministryId)->find($request->payload['object_id']);
            $visible = $verification !== null && $verification->status === 'in_review'
                && $verification->prescreen_completed && $verification->basis_file_id !== null
                && $this->vetting->reviewer($request->payload['account_id'], $verification->attributesToArray());

            return new HandlerResult(['result' => ['visible' => $visible, 'revision' => $visible ? $verification->basis_revision : 0]]);
        });
    }
}
