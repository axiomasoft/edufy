<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Voice\VoiceDriverNotConfigured;
use AiCore\Infrastructure\Composition\FakeProviderGuard;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class VoiceDriverManager implements VoiceSessionPort
{
    public function __construct(private FakeVoiceSessionDriver|false|null $fake = null) {}

    public function open(VoiceSessionRequest $request): VoiceSessionHandle
    {
        $driver = $this->driver();
        app(InteractiveConsentGate::class)->assertVoiceProcessing(studentId: $request->studentId);

        return $driver->open($request);
    }

    public function close(VoiceSessionHandle $handle): void
    {
        $this->driver()->close($handle);
    }

    public function onTranscript(callable $listener): void
    {
        $this->driver()->onTranscript($listener);
    }

    private function driver(): VoiceSessionPort
    {
        $driver = config(key: 'aicore.voice.driver');
        $driverName = is_string($driver) ? $driver : '';
        if ($driverName === 'fake') {
            FakeProviderGuard::assertAllowed('fake_voice');
        }

        return match ($driverName) {
            'loqum' => app(Drivers\LoqumVoiceSessionDriver::class),
            'fake' => OwnerAdmission::resolve($this->fake, FakeVoiceSessionDriver::class),
            '' => throw new VoiceDriverNotConfigured($this->emptyDriverMessage()),
            default => throw new VoiceDriverNotConfigured("Голосовой драйвер [{$driverName}] не зарегистрирован."),
        };
    }

    private function emptyDriverMessage(): string
    {
        $profile = app()->isProduction() ? 'production' : 'текущем окружении';

        return "Голосовой драйвер не настроен: пустой драйвер запрещён в {$profile}.";
    }
}
