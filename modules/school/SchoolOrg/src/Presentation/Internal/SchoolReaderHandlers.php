<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use SchoolOrg\Contracts\SchoolReader;

/** C1.1: school.school_reader.get over the existing SchoolReader use case. */
final readonly class SchoolReaderHandlers
{
    public function __construct(private SchoolWireScope $scope, private SchoolReader $schools) {}

    public function get(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->scope->run($request, function () use ($schoolId): HandlerResult {
            $school = $this->schools->get($schoolId);

            return new HandlerResult(['result' => $school === null ? null : [
                'id' => $school->id,
                'timezone' => $school->timezone,
                'is_active' => $school->isActive,
                'country_id' => $school->countryId,
                'region_id' => $school->regionId,
            ]]);
        });
    }
}
