<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface VoiceSessionPort
{
    public function open(VoiceSessionRequest $request): VoiceSessionHandle;

    public function close(VoiceSessionHandle $handle): void;

    /**
     * @param  callable(string, VoiceSessionHandle): void  $listener
     */
    public function onTranscript(callable $listener): void;
}
