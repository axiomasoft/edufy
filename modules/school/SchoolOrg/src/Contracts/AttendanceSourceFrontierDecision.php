<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use InvalidArgumentException;

/**
 * Qualification result for an owner's historical baseline and change frontier.
 * Never fabricates a historical baseline from a current snapshot.
 */
final readonly class AttendanceSourceFrontierDecision
{
    /** @var list<string> */
    public array $gaps;

    /**
     * @param  list<string>  $gaps
     */
    public function __construct(
        public string $completeness,
        public string $validity,
        public ?string $checkpoint,
        public ?string $missingInput,
        array $gaps,
    ) {
        if (! in_array($this->completeness, ['complete', 'partial'], true)
            || ! in_array($this->validity, ['current', 'stale', 'revoked', 'unknown'], true)) {
            throw new InvalidArgumentException('Invalid source frontier completeness or validity.');
        }
        $normalized = array_values(array_unique(array_filter($gaps, static fn (mixed $g): bool => is_string($g) && $g !== '')));
        if (count($normalized) !== count($gaps)) {
            throw new InvalidArgumentException('Source frontier gaps must be non-empty unique strings.');
        }
        if ($this->completeness === 'complete'
            && ($this->validity !== 'current' || $this->checkpoint === null || $this->checkpoint === '' || $this->missingInput !== null || $normalized !== [])) {
            throw new InvalidArgumentException('Complete source frontier requires current validity, checkpoint, null missingInput and zero gaps.');
        }
        if ($this->completeness === 'partial' && ($this->checkpoint !== null || $normalized === [])) {
            throw new InvalidArgumentException('Partial source frontier cannot carry a completion checkpoint and must name its gaps.');
        }
        $this->gaps = $normalized;
    }

    public static function partial(string $missingInput, array $gaps, string $validity = 'current'): self
    {
        return new self('partial', $validity, null, $missingInput, $gaps);
    }

    public static function complete(string $checkpoint): self
    {
        return new self('complete', 'current', $checkpoint, null, []);
    }
}
