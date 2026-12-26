<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\SchoolAudienceReader;
use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Contracts\SchoolWireScope;

/**
 * school.structure.read: the school, its classes (<= 200), one academic year and the highest active grade, as
 * selected by `include`. Always inside the caller's school tenant; a class of another school is omitted.
 */
final readonly class StructureHandlers
{
    private const array INCLUDES = ['school', 'classes', 'academic_year', 'max_active_grade'];

    public function __construct(
        private SchoolWireScope $scope,
        private SchoolReader $schools,
        private SchoolClassReader $classes,
        private SchoolAudienceReader $archive,
    ) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $schoolId = $request->payload['school_id'] ?? null;
        if (! is_string($schoolId) || $request->scope['owner'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $this->scope->assertSchool($request, $schoolId);
        $include = $this->include($request->payload['include'] ?? null);
        $classIds = $this->uuids($request->payload['class_ids'] ?? [], '/payload/class_ids');
        $yearId = $request->payload['academic_year_id'] ?? null;
        if ($yearId !== null && (! is_string($yearId) || ! Str::isUuid($yearId))) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/academic_year_id', 'reason' => 'school.structure_academic_year_uuid']]);
        }

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => [
            'school' => in_array('school', $include, true)
                ? $this->school($schoolId, $request->scope['purpose'] === 'structure.read.billing_profile') : null,
            'classes' => in_array('classes', $include, true) ? $this->classRows($schoolId, $classIds) : [],
            'academic_year' => in_array('academic_year', $include, true) && is_string($yearId)
                ? ['id' => $yearId, 'next_academic_year_id' => $this->classes->nextAcademicYearId($yearId)] : null,
            'max_active_grade' => in_array('max_active_grade', $include, true) ? $this->classes->maxActiveGrade($schoolId) : null,
        ]]));
    }

    /** @return array<string, bool|int|string|null>|null */
    private function school(string $schoolId, bool $includeBillingProfile): ?array
    {
        $school = $this->schools->get($schoolId);

        if ($school === null) {
            return null;
        }

        $result = [
            'id' => $school->id,
            'timezone' => $school->timezone,
            'is_active' => $school->isActive,
            'country_id' => $school->countryId,
            'region_id' => $school->regionId,
        ];

        return $includeBillingProfile ? $result + [
            'billing_classification_status' => $school->billingClassificationStatus,
            'ownership_kind' => $school->ownershipKind,
            'billing_mode' => $school->billingMode,
            'billing_profile_revision' => $school->billingProfileRevision,
            'billing_profile_classified_at' => $school->billingProfileClassifiedAt,
        ] : $result;
    }

    /**
     * @param  list<string>  $classIds
     * @return list<array{id: string, school_id: string, academic_year_id: string, grade: int, is_active: bool, year_is_current: bool}>
     */
    private function classRows(string $schoolId, array $classIds): array
    {
        $rows = [];
        foreach ($classIds as $classId) {
            $class = $this->classes->get($classId);
            $facts = $this->archive->classArchiveFacts($classId);
            if ($class === null || $facts === null || $class->schoolId !== $schoolId) {
                continue;
            }
            $rows[] = ['id' => $class->id, 'school_id' => $class->schoolId, 'academic_year_id' => $class->academicYearId,
                'grade' => $class->grade, 'is_active' => $class->isActive, 'year_is_current' => $facts['year_is_current']];
        }

        return $rows;
    }

    /** @return list<string> */
    private function include(mixed $include): array
    {
        if ($include === null) {
            return self::INCLUDES;
        }
        if (! is_array($include) || ! array_is_list($include) || array_diff($include, self::INCLUDES) !== []) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/include', 'reason' => 'school.structure_include_unknown']]);
        }

        return $include;
    }

    /** @return list<string> */
    private function uuids(mixed $ids, string $pointer): array
    {
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 200) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => $pointer, 'reason' => 'school.structure_class_ids_0_to_200']]);
        }
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => $pointer, 'reason' => 'school.structure_class_id_uuid']]);
            }
        }

        return array_values(array_unique($ids));
    }
}
