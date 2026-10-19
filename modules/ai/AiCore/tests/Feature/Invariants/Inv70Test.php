<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\RecordVlmResult;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;

require_once __DIR__.'/interactive-support.php';

describe('AiCoreInvariants inv 70', function (): void {
    it('applies the socratic gate in every media mode', function (): void {
        $guard = new SocraticOutputGuard;
        $solution = ['answer' => 'Шаг 1: x = 2. Ответ: 2.'];
        foreach (RealtimeMediaMode::cases() as $mode) {
            expect($guard->guard(output: $solution)['hit'])->toBeTrue($mode->value);
        }

        $close = (string) file_get_contents((new ReflectionClass(CloseSession::class))->getFileName());
        $record = (string) file_get_contents((new ReflectionClass(RecordVlmResult::class))->getFileName());

        expect(interactiveSocraticModeSkips(source: $close))->toBe([])
            ->and(interactiveSocraticModeSkips(source: $record))->toBe([])
            ->and($close)->toContain('SocraticOutputGuard::class)->guard(')
            ->and($record)->toContain('SocraticOutputGuard::class)->guard(');
    });

    it('negative ritual: skipping the gate for one media mode is detected', function (): void {
        $source = <<<'PHP'
            if ($mode === 'hybrid') { return $raw; }
            $this->guard->guard($raw);
            PHP;

        expect(interactiveSocraticModeSkips(source: $source))->toBe(['hybrid']);
    });
});
