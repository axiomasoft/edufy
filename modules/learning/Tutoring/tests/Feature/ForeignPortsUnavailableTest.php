<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tutoring\Application\Ports\Ai\TutorSessions;
use Tutoring\Application\Ports\Commerce\EntitlementReader;
use Tutoring\Application\Ports\Content\LibraryReader;
use Tutoring\Application\Ports\Identity\AccountReader;
use Tutoring\Infrastructure\Unavailable\AiTutorSessions;
use Tutoring\Infrastructure\Unavailable\CommerceEntitlementReader;
use Tutoring\Infrastructure\Unavailable\ContentLibraryReader;
use Tutoring\Infrastructure\Unavailable\IdentityAccountReader;

/** C3.2: learning skeleton — every foreign port refuses with its declared reason before SQL or HTTP. */
it('binds every foreign port to an adapter that refuses before any IO', function (string $port, string $adapter, string $method, string $operation, string $owner): void {
    $queries = [];
    DB::connection()->beforeExecuting(function (string $sql) use (&$queries): never {
        $queries[] = $sql;

        throw new LogicException('A skeleton foreign port must refuse before SQL.');
    });
    Http::fake();
    Http::preventStrayRequests();

    $arguments = match ($method) {
        'isEntitled' => [(string) Str::uuid7(), 'course:x'],
        'start' => [(string) Str::uuid7(), (string) Str::uuid7()],
        default => [(string) Str::uuid7()],
    };
    $unavailable = null;
    $bound = app($port);
    expect($bound)->toBeInstanceOf($adapter);

    try {
        $bound->{$method}(...$arguments);
    } catch (CapabilityUnavailable $error) {
        $unavailable = $error;
    }

    expect($unavailable)->toBeInstanceOf(CapabilityUnavailable::class)
        ->and($unavailable?->operation)->toBe($operation)
        ->and($unavailable?->owner)->toBe($owner)
        ->and($unavailable?->reason)->toBe('skeleton_not_implemented')
        ->and($queries)->toBe([]);
    Http::assertNothingSent();
})->with([
    'identity' => [AccountReader::class, IdentityAccountReader::class, 'exists', 'learning.identity.account_reader.exists', 'identity'],
    'content' => [LibraryReader::class, ContentLibraryReader::class, 'materialExists', 'learning.content.library_reader.material_exists', 'content'],
    'commerce' => [EntitlementReader::class, CommerceEntitlementReader::class, 'isEntitled', 'learning.commerce.entitlements.check', 'commerce'],
    'ai' => [TutorSessions::class, AiTutorSessions::class, 'start', 'learning.ai.tutor_sessions.start', 'ai'],
]);
