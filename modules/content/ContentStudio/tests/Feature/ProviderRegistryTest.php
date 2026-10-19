<?php

declare(strict_types=1);

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\GenerationResult;
use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\ProviderResidency;
use ContentStudio\Contracts\TtsAdapter;
use ContentStudio\Contracts\VideoGenAdapter;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use ContentStudio\Infrastructure\Providers\ProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rejects video adapter registration without declared residency on bootstrap', function (): void {
    $registry = new ProviderRegistry;

    $broken = new readonly class implements VideoGenAdapter
    {
        public function descriptor(): ProviderDescriptor
        {
            return new ProviderDescriptor(
                adapterName: 'broken_video',
                residency: null,
                processingCountries: ['US'],
                supportsVoiceCloning: false,
                capabilities: ['video_gen'],
                performsIdentification: false,
            );
        }

        public function generate(GenerationRequest $request): GenerationResult
        {
            return new GenerationResult(externalRef: null, storageRef: null);
        }
    };

    expect(fn () => $registry->registerVideo(adapter: $broken))
        ->toThrow(LogicException::class, 'резидентность');
});

it('registers default fake adapters without voice cloning', function (): void {
    $registry = app(ProviderRegistry::class);

    foreach ($registry->allDescriptors() as $descriptor) {
        expect($descriptor->residency)->not->toBeNull()
            ->and($descriptor->processingCountries)->not->toBeEmpty()
            ->and($descriptor->supportsVoiceCloning)->toBeFalse();
    }
});

it('bootstraps fake video and tts adapters from the service provider', function (): void {
    expect(app(ProviderRegistry::class)->video(adapterName: FakeVideoGenAdapter::ADAPTER_NAME)->descriptor()->residency)
        ->toBe(ProviderResidency::Foreign);
});

it('rejects adapters that declare voice cloning support', function (): void {
    $registry = new ProviderRegistry;

    $cloner = new readonly class implements VideoGenAdapter
    {
        public function descriptor(): ProviderDescriptor
        {
            return new ProviderDescriptor(
                adapterName: 'voice_clone_video',
                residency: ProviderResidency::Foreign,
                processingCountries: ['US'],
                supportsVoiceCloning: true,
                capabilities: ['video_gen'],
                performsIdentification: false,
            );
        }

        public function generate(GenerationRequest $request): GenerationResult
        {
            return new GenerationResult(externalRef: null, storageRef: null);
        }
    };

    expect(fn () => $registry->registerVideo(adapter: $cloner))
        ->toThrow(LogicException::class, 'Клонирование голоса');
});

it('refuses unregistered production adapters and does not invent VideoProviderPort', function (): void {
    $registry = app(ProviderRegistry::class);

    expect(interface_exists('ContentStudio\\Contracts\\VideoProviderPort'))->toBeFalse();
    expect(interface_exists(VideoGenAdapter::class))->toBeTrue();
    expect(interface_exists(TtsAdapter::class))->toBeTrue();
    expect(fn () => $registry->video(adapterName: 'kling'))
        ->toThrow(LogicException::class, 'Незарегистрированный видео-адаптер kling.');
    expect(fn () => $registry->tts(adapterName: 'elevenlabs'))
        ->toThrow(LogicException::class, 'Незарегистрированный TTS-адаптер elevenlabs.');
});
