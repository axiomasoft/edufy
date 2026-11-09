<?php

declare(strict_types=1);

namespace Analytics\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

/** Consolidated read boundary; the existing handlers retain scope, suppression and JSON map semantics. */
final readonly class SchoolFactsHandlers
{
    public function __construct(private GovernmentSchoolFactsWireHandlers $facts) {}

    public function read(OperationRequest $request): HandlerResult
    {
        return match ($request->payload['form']) {
            'daily_dashboard' => $this->facts->dailyFacts($request),
            'academic_year' => $this->facts->academicYearOn($request),
            'contingent_counts' => $this->facts->contingentCounts($request),
            'report_counts' => $this->facts->reportCounts($request),
            default => throw new WireException(ErrorCode::Invalid),
        };
    }
}
