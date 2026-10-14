<?php

declare(strict_types=1);

namespace Journal\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Journal\Contracts\SchoolAttestationCountsReader;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C2.2: school.school_attestation_counts_reader.counts — aggregate GIA counts for one school and academic year
 * (no student ids leave the school). The caller must be scoped to that school.
 */
final readonly class AttestationCountsWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private SchoolAttestationCountsReader $counts) {}

    public function counts(OperationRequest $request): HandlerResult
    {
        $p = $request->payload;
        foreach (['school_id', 'academic_year_id'] as $key) {
            if (! is_string($p[$key] ?? null) || ! Str::isUuid($p[$key])) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$key, 'reason' => 'school.uuid_required']]);
            }
        }
        foreach (['year_start', 'snapshot_date'] as $key) {
            if (! is_string($p[$key] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $p[$key])) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$key, 'reason' => 'school.date_required']]);
            }
        }
        $this->scope->assertSchool($request, $p['school_id']);

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => array_map('intval',
            $this->counts->counts(schoolId: $p['school_id'], academicYearId: $p['academic_year_id'], yearStart: $p['year_start'], snapshotDate: $p['snapshot_date']))]));
    }
}
