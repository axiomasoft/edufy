<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\TtsAdapter;
use ContentStudio\Contracts\VideoGenAdapter;
use LogicException;

final class ProviderRegistry
{
    /** @var array<string, VideoGenAdapter> */
    private array $video = [];

    /** @var array<string, TtsAdapter> */
    private array $tts = [];

    public function isInitialized(): bool
    {
        return $this->video !== [] || $this->tts !== [];
    }

    public function registerVideo(VideoGenAdapter $adapter): void
    {
        $descriptor = $adapter->descriptor();
        $this->assertDescriptor(adapterKind: 'video', descriptor: $descriptor);

        if (isset($this->video[$descriptor->adapterName])) {
            throw new LogicException("Видео-адаптер {$descriptor->adapterName} уже зарегистрирован.");
        }

        $this->video[$descriptor->adapterName] = $adapter;
    }

    public function registerTts(TtsAdapter $adapter): void
    {
        $descriptor = $adapter->descriptor();
        $this->assertDescriptor(adapterKind: 'tts', descriptor: $descriptor);

        if (isset($this->tts[$descriptor->adapterName])) {
            throw new LogicException("TTS-адаптер {$descriptor->adapterName} уже зарегистрирован.");
        }

        $this->tts[$descriptor->adapterName] = $adapter;
    }

    public function video(string $adapterName): VideoGenAdapter
    {
        return $this->video[$adapterName] ?? throw new LogicException("Незарегистрированный видео-адаптер {$adapterName}.");
    }

    public function tts(string $adapterName): TtsAdapter
    {
        return $this->tts[$adapterName] ?? throw new LogicException("Незарегистрированный TTS-адаптер {$adapterName}.");
    }

    /**
     * @return list<ProviderDescriptor>
     */
    public function allDescriptors(): array
    {
        $descriptors = [];

        foreach ($this->video as $adapter) {
            $descriptors[] = $adapter->descriptor();
        }

        foreach ($this->tts as $adapter) {
            $descriptors[] = $adapter->descriptor();
        }

        return $descriptors;
    }

    private function assertDescriptor(string $adapterKind, ProviderDescriptor $descriptor): void
    {
        if ($descriptor->adapterName === '') {
            throw new LogicException("Имя {$adapterKind}-адаптера не может быть пустым.");
        }

        if ($descriptor->residency === null) {
            throw new LogicException("Адаптер {$descriptor->adapterName} обязан декларировать резидентность обработки.");
        }

        if ($descriptor->processingCountries === []) {
            throw new LogicException("Адаптер {$descriptor->adapterName} обязан декларировать processing_countries.");
        }

        if ($descriptor->supportsVoiceCloning) {
            throw new LogicException("Клонирование голоса не активируется в текущей фазе ({$descriptor->adapterName}).");
        }

        if ($descriptor->performsIdentification === null) {
            throw new LogicException("Адаптер {$descriptor->adapterName} обязан декларировать performs_identification.");
        }

        if ($descriptor->performsIdentification) {
            throw new LogicException("Идентификация запрещена в периметре плана ({$descriptor->adapterName}).");
        }
    }
}
