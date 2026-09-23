<?php

declare(strict_types=1);

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\GenerationResult;
use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\ProviderResidency;
use ContentStudio\Contracts\VideoGenAdapter;
use ContentStudio\Infrastructure\Providers\ProviderRegistry;

it('rejects an adapter that does not declare performs_identification', function (): void {
    $registry = new ProviderRegistry;
    $adapter = identificationAdapter(name: 'undeclared_video', performsIdentification: null);

    expect(fn () => $registry->registerVideo(adapter: $adapter))
        ->toThrow(LogicException::class, 'обязан декларировать performs_identification');
});

it('rejects an adapter that performs identification', function (): void {
    $registry = new ProviderRegistry;
    $adapter = identificationAdapter(name: 'identifier_video', performsIdentification: true);

    expect(fn () => $registry->registerVideo(adapter: $adapter))
        ->toThrow(LogicException::class, 'Идентификация запрещена');
});

it('rejects an adapter that declares voice cloning', function (): void {
    $registry = new ProviderRegistry;
    $adapter = identificationAdapter(name: 'cloning_video', performsIdentification: false, supportsVoiceCloning: true);

    expect(fn () => $registry->registerVideo(adapter: $adapter))
        ->toThrow(LogicException::class, 'Клонирование голоса');
});

function identificationAdapter(string $name, ?bool $performsIdentification, bool $supportsVoiceCloning = false): VideoGenAdapter
{
    return new readonly class($name, $performsIdentification, $supportsVoiceCloning) implements VideoGenAdapter
    {
        public function __construct(
            private string $name,
            private ?bool $performsIdentification,
            private bool $supportsVoiceCloning,
        ) {}

        public function descriptor(): ProviderDescriptor
        {
            return new ProviderDescriptor(
                adapterName: $this->name,
                residency: ProviderResidency::Ru,
                processingCountries: ['RU'],
                supportsVoiceCloning: $this->supportsVoiceCloning,
                capabilities: ['video_gen'],
                performsIdentification: $this->performsIdentification,
            );
        }

        public function generate(GenerationRequest $request): GenerationResult
        {
            return new GenerationResult(externalRef: null, storageRef: null);
        }
    };
}
