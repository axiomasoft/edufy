<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DateTimeImmutable;

/**
 * Owning Timetable materialization manifest for a class term [starts_on, ends_on] (I02 M5).
 */
final readonly class TimetableMaterializationManifest
{
    public const VERSION = 'timetable.class-term-materialization.v1';

    public string $revision;

    /** @var list<TimetableMaterializationSlot> */
    public array $slots;

    /** @var list<TimetableMaterializationSlot> */
    public array $unresolvedCrossClassSlots;

    /** @var list<string> */
    public array $gaps;

    /**
     * @param  list<TimetableMaterializationSlot>  $slots
     * @param  list<TimetableMaterializationSlot>  $unresolvedCrossClassSlots
     * @param  list<array<string, mixed>>  $outgoingMoves
     * @param  list<array<string, mixed>>  $incomingMoves
     * @param  array<string, mixed>  $dependencies
     * @param  list<string>  $gaps
     */
    public function __construct(
        public ClassTermSelection $selection,
        public string $contextRevision,
        public string $teachingRevision,
        public string $parityRule,
        public string $startsOn,
        public string $endsOn,
        array $slots,
        array $unresolvedCrossClassSlots,
        public array $outgoingMoves,
        public array $incomingMoves,
        public array $dependencies,
        public ReportingCaptureCut $captureCut,
        array $gaps,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        if (! in_array($this->parityRule, ['iso_calendar_week', 'term_relative'], true)) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_parity_rule_invalid');
        }
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $this->startsOn);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $this->endsOn);
        if ($from === false || $from->format('Y-m-d') !== $this->startsOn
            || $to === false || $to->format('Y-m-d') !== $this->endsOn
            || $this->startsOn >= $this->endsOn) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_period_invalid');
        }
        if (new DateTimeImmutable($this->observedAt) > new DateTimeImmutable($this->fetchedAt)) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_clock_order');
        }
        usort($slots, static fn (TimetableMaterializationSlot $a, TimetableMaterializationSlot $b): int => strcmp($a->slotKey(), $b->slotKey()));
        usort($unresolvedCrossClassSlots, static fn (TimetableMaterializationSlot $a, TimetableMaterializationSlot $b): int => strcmp($a->slotKey(), $b->slotKey()));
        $seen = [];
        foreach ([...$slots, ...$unresolvedCrossClassSlots] as $slot) {
            $key = $slot->slotKey();
            if (isset($seen[$key])) {
                throw new AttendanceMaterializationClosureUnavailable('materialization_slot_duplicate');
            }
            $seen[$key] = true;
        }
        $this->slots = array_values($slots);
        $this->unresolvedCrossClassSlots = array_values($unresolvedCrossClassSlots);
        $normalizedGaps = array_values(array_unique(array_filter($gaps, static fn (mixed $g): bool => is_string($g) && $g !== '')));
        sort($normalizedGaps, SORT_STRING);
        $this->gaps = $normalizedGaps;
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION,
            'scope' => $this->selection->ids(),
            'context_revision' => $this->contextRevision,
            'teaching_revision' => $this->teachingRevision,
            'parity_rule' => $this->parityRule,
            'from' => $this->startsOn,
            'to' => $this->endsOn,
            'slots' => array_map(static fn (TimetableMaterializationSlot $s): array => $s->toArray(), $this->slots),
            'unresolved_cross_class_slots' => array_map(static fn (TimetableMaterializationSlot $s): array => $s->toArray(), $this->unresolvedCrossClassSlots),
            'outgoing_moves' => $this->outgoingMoves,
            'incoming_moves' => $this->incomingMoves,
            'dependencies' => $this->dependencies,
            'capture_cut' => ['epoch' => $this->captureCut->epoch, 'cursor' => $this->captureCut->cursor],
            'gaps' => $this->gaps,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
