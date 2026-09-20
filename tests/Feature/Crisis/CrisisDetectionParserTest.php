<?php

declare(strict_types=1);

use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisDetectionResult;
use AiCore\Infrastructure\Agents\CrisisAgent;
use LogicException;

it('parses valid crisis output through the public parser contract', function (): void {
    $parser = app(CrisisDetectionParser::class);
    $result = $parser->parse([
        'detected' => true,
        'category' => 'self_harm',
        'confidence' => 0.91,
        'excerpt' => 'фрагмент',
    ]);

    expect($result)->toBeInstanceOf(CrisisDetectionResult::class)
        ->and($result->detected)->toBeTrue()
        ->and($result->category)->toBe('self_harm')
        ->and($result->confidence)->toBe(0.91)
        ->and($result->excerpt)->toBe('фрагмент');
});

it('rejects malformed crisis output consistently for agent and parser', function (): void {
    $parser = app(CrisisDetectionParser::class);
    $agent = app(CrisisAgent::class);

    $malformed = ['detected' => 'yes', 'category' => '', 'confidence' => null];

    expect(fn () => $parser->parse($malformed))->toThrow(LogicException::class);
    expect(fn () => $agent->parseDetection($malformed))->toThrow(LogicException::class);
});

it('treats empty excerpt as null', function (): void {
    $result = app(CrisisDetectionParser::class)->parse([
        'detected' => false,
        'category' => 'none',
        'confidence' => 0.1,
        'excerpt' => '',
    ]);

    expect($result->excerpt)->toBeNull();
});
