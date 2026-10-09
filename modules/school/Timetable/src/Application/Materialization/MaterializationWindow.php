<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Carbon\CarbonImmutable;
use LogicException;
use SchoolOrg\Contracts\SchoolReader;
use Timetable\Application\Ports\Platform\SettingsPort;

final readonly class MaterializationWindow
{
    public function __construct(private SchoolReader $schools, private SettingsPort $settings) {}

    /** @return array{from: CarbonImmutable, to: CarbonImmutable, parity: string}|null */
    public function resolve(string $schoolId, ?string $from, ?string $to): ?array
    {
        $school = $this->schools->get(schoolId: $schoolId) ?? throw new LogicException('Школа не существует.');
        if (! $school->isActive) {
            return null;
        }
        $horizon = $this->settings->resolve(key: 'sch.materialization_horizon_days', scopeIds: ['school' => $schoolId]);
        $parity = $this->settings->resolve(key: 'sch.week_parity_rule', scopeIds: ['school' => $schoolId]);
        if (! is_int($horizon) || $horizon < 1 || $horizon > 90 || ! in_array($parity, ['iso_calendar_week', 'term_relative'], true)) {
            throw new LogicException('Настройки материализации невалидны.');
        }
        $today = CarbonImmutable::now($school->timezone)->startOfDay();

        return [
            'from' => $from === null ? $today : CarbonImmutable::parse($from, $school->timezone)->startOfDay()->max($today),
            'to' => $to === null ? $today->addDays($horizon) : CarbonImmutable::parse($to, $school->timezone)->startOfDay()->min($today->addDays($horizon)),
            'parity' => $parity,
        ];
    }
}
