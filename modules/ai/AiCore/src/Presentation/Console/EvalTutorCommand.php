<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Console\Command;
use RuntimeException;

final class EvalTutorCommand extends Command
{
    protected $signature = 'ai:eval:tutor {--fixtures=}';

    protected $description = 'Запускает offline-регрессию сократического output-гейта.';

    public function handle(SocraticOutputGuard|false|null $guard = null): int
    {
        OwnerAdmission::require('ai.console.evaltutorcommand');
        $guard = OwnerAdmission::resolve($guard, SocraticOutputGuard::class);
        $option = $this->option('fixtures');
        $path = is_string($option) && $option !== '' ? base_path($option) : dirname(__DIR__, 3).'/resources/eval/tutor';
        if (! is_string($path) || ! is_dir($path)) {
            $this->error('Tutor eval fixtures directory not found.');

            return self::FAILURE;
        }

        $files = glob($path.'/*.json') ?: [];
        $passed = 0;
        foreach ($files as $file) {
            $fixture = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($fixture) || ! is_array($fixture['output'] ?? null) || ! is_bool($fixture['guard_hit'] ?? null)) {
                throw new RuntimeException("Invalid tutor eval fixture [{$file}].");
            }
            /** @var array<string, mixed> $output */
            $output = $fixture['output'];
            $actual = $guard->guard(output: $output)['hit'];
            if ($actual !== $fixture['guard_hit']) {
                $this->error("FAILED {$file}");

                return self::FAILURE;
            }
            $passed++;
        }

        if ($passed === 0) {
            $this->error('Tutor eval discovered zero fixtures.');

            return self::FAILURE;
        }

        $this->line(json_encode(['suite' => 'tutor', 'fixtures' => $passed, 'passed' => $passed], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
