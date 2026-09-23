<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

final readonly class KbCacheKey
{
    public const TTL = 60;

    public function topic(string $topicId): string
    {
        return "kb:{$topicId}";
    }

    /**
     * @param  array<string, string|null>  $scopeIds
     */
    public function resolve(string $topicKey, array $scopeIds, ?int $studentAge, string $generation): string
    {
        $chain = $scopeIds;
        ksort($chain);

        return $topicKey.':chain:'.hash(
            algo: 'sha256',
            data: json_encode(['scopes' => $chain, 'age' => $studentAge], JSON_THROW_ON_ERROR),
        ).':'.$generation;
    }
}
