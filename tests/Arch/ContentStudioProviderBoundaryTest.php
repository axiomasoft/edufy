<?php

declare(strict_types=1);

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\TtsAdapter;
use ContentStudio\Contracts\VideoGenAdapter;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Support\Facades\File;

it('forbids provider SDK imports outside ContentStudio Infrastructure/Providers', function (): void {
    $allowPrefix = 'modules/content/ContentStudio/src/Infrastructure/Providers/';
    $patterns = [
        '/\buse\s+OpenAI\\\\/',
        '/\buse\s+RunwayML\\\\/',
        '/\buse\s+ElevenLabs\\\\/',
        '/\buse\s+Kling\\\\/',
    ];

    $violations = [];

    foreach (File::allFiles(base_path('modules/content/ContentStudio')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        if (str_starts_with($path, $allowPrefix)) {
            continue;
        }

        $source = File::get($file->getPathname());
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $source) === 1) {
                $violations[] = $path;

                break;
            }
        }
    }

    expect($violations)->toBe([]);
});

it('keeps vendor names out of ContentStudio Domain and Application layers', function (): void {
    $roots = [
        'modules/content/ContentStudio/src/Domain',
        'modules/content/ContentStudio/src/Application',
    ];
    $needle = '/Kling|Runway|Veo|ElevenLabs|SpeechKit/';
    $violations = [];

    foreach ($roots as $root) {
        foreach (File::allFiles(base_path($root)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if (preg_match($needle, File::get($file->getPathname())) === 1) {
                $violations[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }

    expect($violations)->toBe([]);
});

it('does not expose PersonalData model fields on GenerationRequest', function (): void {
    $requestReflection = new ReflectionClass(GenerationRequest::class);

    foreach ($requestReflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $type = $property->getType();
        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            continue;
        }

        $class = $type->getName();
        if (! class_exists($class)) {
            continue;
        }

        expect((new ReflectionClass($class))->getAttributes(PersonalData::class))->toBe([]);
    }

    $payload = (new GenerationRequest(
        moduleId: '00000000-0000-4000-8000-000000000001',
        sceneId: null,
        promptPayload: ['kb_excerpt' => 'Урок о дробях.'],
    ))->toPayload();

    expect($payload)->not->toHaveKey('student_id')
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain('student_id');
});

it('keeps provider ports at VideoGenAdapter and TtsAdapter without VideoProviderPort', function (): void {
    expect(interface_exists(VideoGenAdapter::class))->toBeTrue();
    expect(interface_exists(TtsAdapter::class))->toBeTrue();
    expect(interface_exists('ContentStudio\\Contracts\\VideoProviderPort'))->toBeFalse();
    expect(class_exists('ContentStudio\\Contracts\\VideoProviderPort'))->toBeFalse();

    $violations = [];
    foreach (File::allFiles(base_path('modules/content/ContentStudio')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        if (str_contains(File::get($file->getPathname()), 'VideoProviderPort')) {
            $violations[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($violations)->toBe([]);
});
