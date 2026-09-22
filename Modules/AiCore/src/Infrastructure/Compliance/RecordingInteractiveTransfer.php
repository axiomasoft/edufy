<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Compliance;

use AiCore\Contracts\InteractiveTransferPort;

/** Локальная заглушка: вызов не покидает процесс и не подменяет решение гейта. */
final class RecordingInteractiveTransfer implements InteractiveTransferPort
{
    /** @var list<array{adapter: string, kind: string, body: string}> */
    public array $calls = [];

    public function invoke(string $adapterName, string $kind, string $body): void
    {
        $this->calls[] = ['adapter' => $adapterName, 'kind' => $kind, 'body' => $body];
    }
}
