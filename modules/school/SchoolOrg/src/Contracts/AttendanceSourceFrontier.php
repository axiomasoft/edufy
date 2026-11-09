<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DateTimeImmutable;

/**
 * Scoped owner source-completeness and change-frontier envelope for a class-term attendance report (I02 M1-M4).
 * Never discloses student IDs in reportSource(); binds exact revisions, capture cut and explicit gaps.
 */
final readonly class AttendanceSourceFrontier
{
    public const VERSION = 'school.attendance-source-frontier.v1';

    public string $revision;

    /**
     * @param  list<string>  $gaps
     * @param  array<string, mixed>  $evidence
     */
    public function __construct(
        public ClassTermSelection $selection,
        public string $owner,
        public string $existingPort,
        public string $unit,
        public string $startsOn,
        public string $endsOn,
        public string $contextRevision,
        public string $sourceRevision,
        public ReportingCaptureCut $captureCut,
        public string $completeness,
        public string $validity,
        public ?string $checkpoint,
        public ?string $missingInput,
        public array $gaps,
        public array $evidence,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        if (! in_array($this->owner, ['SchoolOrg', 'Contingent'], true)
            || ! in_array($this->unit, ['context', 'student_interval'], true)
            || ($this->owner === 'SchoolOrg') !== ($this->unit === 'context')) {
            throw new AttendanceSourceFrontierUnavailable('frontier_owner_unit_invalid');
        }
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $this->startsOn);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $this->endsOn);
        if ($from === false || $from->format('Y-m-d') !== $this->startsOn
            || $to === false || $to->format('Y-m-d') !== $this->endsOn
            || $this->startsOn >= $this->endsOn) {
            throw new AttendanceSourceFrontierUnavailable('frontier_period_invalid');
        }
        if (new DateTimeImmutable($this->observedAt) > new DateTimeImmutable($this->fetchedAt)) {
            throw new AttendanceSourceFrontierUnavailable('frontier_clock_order');
        }
        $decision = new AttendanceSourceFrontierDecision(
            completeness: $this->completeness,
            validity: $this->validity,
            checkpoint: $this->checkpoint,
            missingInput: $this->missingInput,
            gaps: $this->gaps,
        );
        if ($decision->gaps !== $this->gaps) {
            throw new AttendanceSourceFrontierUnavailable('frontier_gaps_not_normalized');
        }
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION,
            'owner' => $this->owner,
            'unit' => $this->unit,
            'scope' => $this->selection->ids(),
            'from' => $this->startsOn,
            'to' => $this->endsOn,
            'context_revision' => $this->contextRevision,
            'source_revision' => $this->sourceRevision,
            'capture_cut' => ['epoch' => $this->captureCut->epoch, 'cursor' => $this->captureCut->cursor],
            'completeness' => $this->completeness,
            'validity' => $this->validity,
            'checkpoint' => $this->checkpoint,
            'missing_input' => $this->missingInput,
            'gaps' => $this->gaps,
            'evidence' => $this->evidence,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function isComplete(): bool
    {
        return $this->completeness === 'complete'
            && $this->validity === 'current'
            && $this->checkpoint !== null
            && $this->missingInput === null
            && $this->gaps === [];
    }

    /** @return array<string, mixed> */
    public function reportSource(): array
    {
        return [
            'owner' => $this->owner,
            'existing_port' => $this->existingPort,
            'missing_input' => $this->missingInput,
            'returned_scope' => $this->selection->ids(),
            'validity' => $this->validity,
            'availability' => 'available',
            'source_revision' => $this->sourceRevision,
            'checkpoint' => $this->checkpoint,
            'observed_at' => $this->observedAt,
            'fetched_at' => $this->fetchedAt,
            'completeness' => $this->completeness,
            'coverage' => [
                'from' => $this->startsOn,
                'to' => $this->endsOn,
                'gaps' => $this->gaps,
            ],
            'unit' => $this->unit,
        ];
    }
}
