<?php

declare(strict_types=1);

use Government\Application\Vetting\VettingClock;
use Illuminate\Support\ServiceProvider;

/** Test-only scheduling interleaving between the two initial observation clock reads. */
final class ReviewerClockSamplingProvider extends ServiceProvider
{
    public function register(): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new LogicException('Clock sampling fixture requires the canonical testing runtime.');
        }
        $this->app->singleton(VettingClock::class, fn () => new class implements VettingClock
        {
            private bool $first = true;

            private int $monotonic;

            private float $wall;

            public function __construct()
            {
                $this->monotonic = hrtime(true);
                $this->wall = microtime(true);
            }

            public function monotonicNanoseconds(): int
            {
                // Equivalent to descheduling after the first hrtime() and resuming before microtime().
                $gap = $this->first ? 1_000_000_000 : 0;
                $this->first = false;
                $value = $this->monotonic - $gap;
                $this->record('monotonic', $value, $gap);

                return $value;
            }

            public function wallSeconds(): float
            {
                $value = $this->wall;
                $this->record('wall', $value, 0);

                return $value;
            }

            private function record(string $clock, int|float $value, int $gap): void
            {
                $frames = array_map(static fn (array $frame): string => ($frame['class'] ?? '').'::'.$frame['function'],
                    debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6));
                error_log('C2_CLOCK_SAMPLE '.json_encode(['operation_id' => request()->input('operation_id'),
                    'clock' => $clock, 'value' => $value, 'sampling_gap_ns' => $gap, 'frames' => $frames],
                    JSON_THROW_ON_ERROR));
            }
        });
    }
}

return [...require dirname(__DIR__, 5).'/apps/government/bootstrap/providers.php', ReviewerClockSamplingProvider::class];
