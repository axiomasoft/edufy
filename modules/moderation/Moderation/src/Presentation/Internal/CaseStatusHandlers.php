<?php

declare(strict_types=1);

namespace Moderation\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Moderation\Application\Boundary\NamedReports;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Contracts\SchoolModerationAnalyticsReader;

final readonly class CaseStatusHandlers
{
    public function __construct(
        private ModerationQueryScope $scope,
        private NamedReports $reports,
        private ActiveComplaintReader $complaints,
        private SchoolModerationAnalyticsReader $analytics,
    ) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $type = $request->payload['subject_type'];
        $id = $request->payload['subject_id'];
        if ($type === 'school' && ($request->scope['type'] !== 'school' || $request->scope['id'] !== $id)) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/subject_id', 'reason' => 'moderation.tenant_mismatch']]);
        }

        return $this->scope->run($request, function () use ($type, $id): HandlerResult {
            $result = ['active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => null];
            // Reuse the existing owner readers, including the report hold reader's cross-school boolean lookup.
            match ($type) {
                'report' => $result['active'] = $this->complaints->isActive($id),
                'listing' => [$result['has_open_report'], $result['has_confirmed_violation']] = [
                    $this->reports->hasOpenReport('mkt_listings', $id),
                    $this->reports->hasConfirmedViolation('mkt_listings', $id),
                ],
                'school' => $result['open_report_count'] = $this->analytics->openReportCount($id),
                default => throw new WireException(ErrorCode::Invalid),
            };

            return new HandlerResult(['result' => $result]);
        });
    }
}
