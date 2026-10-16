<?php

declare(strict_types=1);

use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Voice\VoiceDriverNotConfigured;
use AiCore\Infrastructure\Compliance\RecordingInteractiveTransfer;
use AiCore\Infrastructure\Llm\FakeLlmDriver;
use AiCore\Infrastructure\Llm\LlmDriverManager;
use AiCore\Infrastructure\Voice\FakeVoiceSessionDriver;
use AiCore\Infrastructure\Voice\VoiceDriverManager;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Str;

/** Run-owned application binding only; never changes a dev .env or process-global APP_ENV. */
function withProviderEnvironment(string $environment, Closure $operation): mixed
{
    $previous = app()->environment();
    app()->instance('env', $environment);
    try {
        return $operation();
    } finally {
        app()->instance('env', $previous);
    }
}

function providerVoiceRequest(): VoiceSessionRequest
{
    return new VoiceSessionRequest((string) Str::uuid7(), (string) Str::uuid7());
}

it('refuses fake LLM output in production through the manager and direct driver', function (): void {
    config(['aicore.llm.driver' => 'fake']);
    withProviderEnvironment('production', function (): void {
        expect(fn () => (new LlmDriverManager(new FakeLlmDriver))->complete('fixture'))
            ->toThrow(CapabilityUnavailable::class, 'production_fake_forbidden');
        expect(fn () => (new FakeLlmDriver)->complete('fixture'))->toThrow(CapabilityUnavailable::class, 'production_fake_forbidden');
    });
});

it('refuses every fake voice effect in production before callbacks or state mutation', function (): void {
    $driver = new FakeVoiceSessionDriver;
    $received = [];
    $driver->onTranscript(function (string $text) use (&$received): void {
        $received[] = $text;
    });
    $handle = $driver->open(providerVoiceRequest());
    withProviderEnvironment('production', function () use ($driver, $handle): void {
        foreach ([fn () => $driver->open(providerVoiceRequest()), fn () => $driver->onTranscript(static fn () => null),
            fn () => $driver->emitFinalTranscript($handle, 'fixture'), fn () => $driver->close($handle)] as $effect) {
            expect($effect)->toThrow(CapabilityUnavailable::class, 'production_fake_forbidden');
        }
    });
    expect($received)->toBe([]);
});

it('refuses a production fake voice selection before consent or provider IO', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    withProviderEnvironment('production', function (): void {
        expect(fn () => (new VoiceDriverManager(new FakeVoiceSessionDriver))->open(providerVoiceRequest()))
            ->toThrow(CapabilityUnavailable::class, 'production_fake_forbidden');
    });
});

it('refuses recording-only interactive transfer in production without reporting a call', function (): void {
    $transfer = new RecordingInteractiveTransfer;
    withProviderEnvironment('production', function () use ($transfer): void {
        expect(fn () => $transfer->invoke('fixture', 'llm', 'fixture'))->toThrow(CapabilityUnavailable::class, 'production_fake_forbidden');
    });
    expect($transfer->calls)->toBe([]);
});

it('retains the explicit local fake LLM fixture', function (): void {
    withProviderEnvironment('testing', function (): void {
        expect((new FakeLlmDriver)->complete('fixture')->model)->toBe('fake-llm');
    });
});

it('retains local fake voice callback and closed-session behavior', function (): void {
    withProviderEnvironment('testing', function (): void {
        $driver = new FakeVoiceSessionDriver;
        $received = [];
        $driver->onTranscript(function (string $text) use (&$received): void {
            $received[] = $text;
        });
        $handle = $driver->open(providerVoiceRequest());
        $driver->emitFinalTranscript($handle, 'fixture');
        $driver->close($handle);
        expect($received)->toBe(['fixture'])
            ->and(fn () => $driver->emitFinalTranscript($handle, 'later'))->toThrow(VoiceDriverNotConfigured::class);
    });
});

it('retains recording-only transfer as an explicit local fixture', function (): void {
    withProviderEnvironment('testing', function (): void {
        $transfer = new RecordingInteractiveTransfer;
        $transfer->invoke('fixture', 'llm', 'fixture');
        expect($transfer->calls)->toBe([['adapter' => 'fixture', 'kind' => 'llm', 'body' => 'fixture']]);
    });
});
