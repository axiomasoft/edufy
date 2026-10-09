<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice;

use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Voice\VoiceDriverNotConfigured;
use Illuminate\Support\Str;

final class FakeVoiceSessionDriver implements VoiceSessionPort
{
    /** @var list<callable(string, VoiceSessionHandle): void> */
    private array $listeners = [];

    /** @var array<string, true> */
    private array $open = [];

    public function open(VoiceSessionRequest $request): VoiceSessionHandle
    {
        $handle = new VoiceSessionHandle(
            externalSessionId: 'fake-'.Str::uuid7()->toString(),
            hostContext: $request->hostContext(),
        );
        $this->open[$handle->externalSessionId] = true;

        return $handle;
    }

    public function close(VoiceSessionHandle $handle): void
    {
        unset($this->open[$handle->externalSessionId]);
    }

    public function onTranscript(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function emitFinalTranscript(VoiceSessionHandle $handle, string $transcript): void
    {
        if (! isset($this->open[$handle->externalSessionId])) {
            throw new VoiceDriverNotConfigured('Голосовая сессия уже закрыта.');
        }

        foreach ($this->listeners as $listener) {
            $listener($transcript, $handle);
        }
    }
}
