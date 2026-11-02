<?php

declare(strict_types=1);

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Government\Application\Vetting\ReviewerAdmission;
use Government\Application\Vetting\VettingClock;

/**
 * fresh() must accept observations inside the window despite non-atomic clock sampling.
 * The owner HTTP regression covers the resulting 503 path; this unit test does not
 * attribute the retained historical operation to that path.
 */
it('accepts host jitter inside the freshness window', function (): void {
    $clock = new FreshnessClock;
    $admission = admissionWithClock($clock);
    $observation = freshnessObservation($clock);

    $clock->monotonic += (int) round(0.2 * 1e9);
    $clock->wall += 1.2;

    $admission->fresh($observation);

    expect($clock->wall - $observation['wall'])->toBeGreaterThan(0.5)
        ->and($clock->wall - $observation['wall'])->toBeLessThan(2.0);
});

it('rejects an observation either clock places outside the window', function (float $monotonic, float $wall): void {
    $clock = new FreshnessClock;
    $admission = admissionWithClock($clock);
    $observation = freshnessObservation($clock);
    $clock->monotonic += (int) round($monotonic * 1e9);
    $clock->wall += $wall;

    try {
        $admission->fresh($observation);
        throw new RuntimeException('expected unavailable');
    } catch (WireException $error) {
        expect($error->error)->toBe(ErrorCode::Unavailable);
    }
})->with([
    'monotonic past the window' => [2.1, 2.1],
    'wall past the window' => [0.2, 2.1],
    'wall clock stepped backwards' => [0.2, -0.1],
]);

function admissionWithClock(VettingClock $clock): ReviewerAdmission
{
    $admission = (new ReflectionClass(ReviewerAdmission::class))->newInstanceWithoutConstructor();
    $property = new ReflectionProperty(ReviewerAdmission::class, 'clock');
    $property->setValue($admission, $clock);

    return $admission;
}

function freshnessObservation(FreshnessClock $clock): array
{
    return [
        'actor' => ['expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
        'started' => $clock->monotonic,
        'wall' => $clock->wall,
        'date' => gmdate('Y-m-d'),
    ];
}

final class FreshnessClock implements VettingClock
{
    public function __construct()
    {
        $this->monotonic = hrtime(true);
        $this->wall = microtime(true);
    }

    public int $monotonic;

    public float $wall;

    public function monotonicNanoseconds(): int
    {
        return $this->monotonic;
    }

    public function wallSeconds(): float
    {
        return $this->wall;
    }
}
