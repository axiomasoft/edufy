<?php

declare(strict_types=1);

namespace EdufyTools\CalendarPlan;

function usesSchoolInitPlan(array $plan): bool
{
    if (($plan['Actual Rows'] ?? null) != 1) {
        return false;
    }

    $pending = [$plan];
    $initPlans = $indexedPlans = [];
    while ($pending !== []) {
        $node = array_pop($pending);
        if (str_contains($node['Filter'] ?? '', 'current_setting')) {
            return false;
        }
        if (($node['Parent Relationship'] ?? '') === 'InitPlan' && $node['Actual Loops'] === 1) {
            $initPlans[] = $node['Subplan Name'];
        }
        if (in_array($node['Index Name'] ?? '', ['org_calendar_days_school_id_index', 'org_calendar_days_scope_uniq'], true)
            && preg_match('/\bschool_id = \((InitPlan [^()]+)\)\.col1\b/', $node['Index Cond'] ?? '', $match)) {
            $indexedPlans[] = $match[1];
        }
        array_push($pending, ...($node['Plans'] ?? []));
    }

    return array_intersect($initPlans, $indexedPlans) !== [];
}
