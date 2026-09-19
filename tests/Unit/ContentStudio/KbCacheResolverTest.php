<?php

declare(strict_types=1);

use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolution;
use ContentStudio\Contracts\KbResolvedEntry;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Infrastructure\Knowledge\CachedKbResolver;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use Illuminate\Support\Facades\Cache;
use Mockery;

it('delegates to the inner resolver only once for repeated identical requests', function (): void {
    $topicId = 'topic-1';
    $context = new KbContext(scopeIds: ['school' => 'school-a'], studentAge: 7);
    $resolution = new KbResolution(entries: [
        new KbResolvedEntry(
            entryId: 'entry-1',
            content: ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['v' => 1]]]],
            matchedScope: 'school',
            mode: KbEntryMode::Override->value,
            matchedByAge: true,
            applicationOrder: 1,
        ),
    ]);

    $inner = Mockery::mock(KbResolverPort::class);
    $inner->shouldReceive('resolve')->once()->andReturn($resolution);

    $cached = new CachedKbResolver(
        inner: $inner,
        cache: Cache::store('array'),
        keys: new KbCacheKey,
    );

    expect($cached->resolve(topicId: $topicId, context: $context)->contents())
        ->toBe($cached->resolve(topicId: $topicId, context: $context)->contents());
});
