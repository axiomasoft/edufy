<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolution;
use ContentStudio\Contracts\KbResolvedEntry;
use ContentStudio\Contracts\KbResolverPort;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

final readonly class CachedKbResolver implements KbResolverPort
{
    public function __construct(
        private KbResolverPort $inner,
        private Repository $cache,
        private KbCacheKey $keys,
    ) {}

    public function resolve(string $topicId, KbContext $context): KbResolution
    {
        if (DB::transactionLevel() > 0) {
            return $this->inner->resolve(topicId: $topicId, context: $context);
        }

        $topicKey = $this->keys->topic(topicId: $topicId);
        $cacheKey = null;

        try {
            $generation = $this->cache->get($topicKey.':generation', '0');
            if (! is_string($generation)) {
                throw new LogicException('Invalid KB cache generation.');
            }

            $cacheKey = $this->keys->resolve(
                topicKey: $topicKey,
                scopeIds: $context->scopeIds,
                studentAge: $context->studentAge,
                generation: $generation,
            );
            /** @var array{entries: list<array<string, mixed>>}|null $cached */
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                return $this->hydrate(payload: $cached);
            }
        } catch (Throwable) {
            $cacheKey = null;
        }

        $resolution = $this->inner->resolve(topicId: $topicId, context: $context);

        if ($cacheKey !== null) {
            try {
                $this->cache->put(key: $cacheKey, value: $this->dehydrate(resolution: $resolution), ttl: KbCacheKey::TTL);
            } catch (Throwable) {
                // Cache outage: resolver remains authoritative.
            }
        }

        return $resolution;
    }

    /** @return array{entries: list<array<string, mixed>>} */
    private function dehydrate(KbResolution $resolution): array
    {
        return [
            'entries' => array_map(
                callback: fn (KbResolvedEntry $entry): array => [
                    'entry_id' => $entry->entryId,
                    'content' => $entry->content,
                    'matched_scope' => $entry->matchedScope,
                    'mode' => $entry->mode,
                    'matched_by_age' => $entry->matchedByAge,
                    'application_order' => $entry->applicationOrder,
                ],
                array: $resolution->entries,
            ),
        ];
    }

    /** @param  array{entries: list<array<string, mixed>>}  $payload */
    private function hydrate(array $payload): KbResolution
    {
        $entries = [];
        foreach ($payload['entries'] as $entry) {
            $content = $entry['content'] ?? null;
            if (! is_array($content)) {
                throw new LogicException('Cached KB entry content must be an array.');
            }
            foreach ($content as $key => $value) {
                if (! is_string($key)) {
                    throw new LogicException('Cached KB entry content must use string keys.');
                }
            }

            $entries[] = new KbResolvedEntry(
                entryId: $this->requiredString($entry, 'entry_id'),
                content: $content,
                matchedScope: $this->requiredString($entry, 'matched_scope'),
                mode: $this->requiredString($entry, 'mode'),
                matchedByAge: $this->requiredBool($entry, 'matched_by_age'),
                applicationOrder: $this->requiredInt($entry, 'application_order'),
            );
        }

        return new KbResolution(entries: $entries);
    }

    /** @param array<string, mixed> $values */
    private function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value)) {
            throw new LogicException("Cached KB entry {$key} must be a string.");
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function requiredBool(array $values, string $key): bool
    {
        $value = $values[$key] ?? null;
        if (! is_bool($value)) {
            throw new LogicException("Cached KB entry {$key} must be a boolean.");
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function requiredInt(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (! is_int($value)) {
            throw new LogicException("Cached KB entry {$key} must be an integer.");
        }

        return $value;
    }
}
