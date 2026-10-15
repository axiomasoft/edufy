<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Str;
use Tutoring\Application\Ports\Ai\TutorSessions;
use Tutoring\Application\Ports\Commerce\EntitlementReader;
use Tutoring\Application\Ports\Content\LibraryReader;
use Tutoring\Application\Ports\Identity\AccountReader;

/** C3.2: learning skeleton — every foreign port has an adapter that refuses (skeleton_not_implemented) before any IO. */
it('binds every foreign port to an adapter that refuses before any IO', function (): void {
    expect(fn () => app(AccountReader::class)->exists((string) Str::uuid7()))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => app(EntitlementReader::class)->isEntitled((string) Str::uuid7(), 'course:x'))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => app(LibraryReader::class)->materialExists((string) Str::uuid7()))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => app(TutorSessions::class)->start((string) Str::uuid7(), (string) Str::uuid7()))->toThrow(CapabilityUnavailable::class);
});
