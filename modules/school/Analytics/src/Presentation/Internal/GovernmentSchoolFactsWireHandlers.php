<?php

declare(strict_types=1);

namespace Analytics\Presentation\Internal;

use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C1.2: school.government_school_facts.* (consumer: government). Answered only in the scope of the school the facts
 * are about; the result is {facts, meta} with suppression and provenance applied by the school.
 */
final readonly class GovernmentSchoolFactsWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private GovernmentSchoolFactsFeed $feed) {}

    public function dailyFacts(OperationRequest $request): HandlerResult
    {
        return $this->answer($request, fn (string $school, array $p): array => $this->feed->daily($school, (string) $p['day'], (int) $p['min_cell']));
    }

    public function academicYearOn(OperationRequest $request): HandlerResult
    {
        return $this->answer($request, fn (string $school, array $p): array => $this->feed->academicYear($school, (string) $p['date']));
    }

    public function contingentCounts(OperationRequest $request): HandlerResult
    {
        return $this->answer($request, fn (string $school, array $p): array => $this->feed->contingent($school, (string) $p['snapshot_date'], (string) $p['year_start']));
    }

    public function reportCounts(OperationRequest $request): HandlerResult
    {
        return $this->answer($request, fn (string $school, array $p): array => $this->feed->report($school, (string) $p['academic_year_id'], (string) $p['snapshot_date'], (string) $p['year_start']));
    }

    /** @param \Closure(string, array<string, mixed>): array<string, mixed> $read */
    private function answer(OperationRequest $request, \Closure $read): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);

        return $this->scope->run($request, function () use ($read, $schoolId, $request): HandlerResult {
            $answer = $read($schoolId, $request->payload);
            if (is_array($answer['facts'] ?? null)) {
                $answer['facts'] = self::maps($answer['facts']);
            }

            return new HandlerResult(['result' => $answer]);
        });
    }

    /**
     * Count maps keyed by class/grade/category are JSON objects even when empty (an empty PHP array would encode as []).
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private static function maps(array $facts): array
    {
        foreach (['students_active_by_class', 'students_by_grade'] as $key) {
            if (($facts[$key] ?? null) === []) {
                $facts[$key] = new \stdClass;
            }
        }
        if (is_array($facts['staff_by_category'] ?? null)) {
            $facts['staff_by_category'] = array_map(fn (mixed $m): mixed => $m === [] ? new \stdClass : $m, $facts['staff_by_category']);
        }

        return $facts;
    }
}
