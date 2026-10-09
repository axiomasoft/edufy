<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use Illuminate\Console\Command;
use RuntimeException;

final class EvalTutorCommand extends Command
{
    protected $signature = 'ai:eval:tutor {--fixtures=tests/Fixtures/Eval/tutor}';

    protected $description = 'Запускает offline-регрессию сократического output-гейта.';

    public function handle(SocraticOutputGuard|false|null $guard = null): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.console.evaltutorcommand');
        $guard = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($guard, \AiCore\Domain\Sessions\Guards\SocraticOutputGuard::class);
        $path = $this->option('fixtures');
        if (! is_string($path) || ! is_dir(base_path($path))) {
            $this->error('Tutor eval fixtures directory not found.');

            return self::FAILURE;
        }

        $files = glob(base_path($path).'/*.json') ?: [];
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
