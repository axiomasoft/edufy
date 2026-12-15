<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use ContentStudio\Application\Knowledge\KbCandidateQuery;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolution;
use ContentStudio\Contracts\KbResolvedEntry;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

final readonly class CachedKbResolver implements KbResolverPort
{
    public function __construct(
        private KbResolverPort|false|null $inner = null,
        private Repository|false|null $cache = null,
        private KbCacheKey|false|null $keys = null,
    ) {}

    public function resolve(string $topicId, KbContext $context): KbResolution
    {
        OwnerAdmission::require('content.infrastructure.knowledge.cachedkbresolver.resolve');
        if (DB::transactionLevel() > 0) {
            return OwnerAdmission::resolve($this->inner, KbResolverPort::class)->resolve(topicId: $topicId, context: $context);
        }

        $topicKey = OwnerAdmission::resolve($this->keys, KbCacheKey::class)->topic(topicId: $topicId);
        $cacheKey = null;
        $cached = null;

        // Platform reads bypass the tenant store. Only the opaque generation is shared.
        if ($this->cache instanceof Repository || ! app(TenantContext::class)->isPlatform()) {
            try {
                $generation = Cache::store('central')->get($topicKey.':generation', '0');
                if (! is_string($generation)) {
                    throw new LogicException('Invalid KB cache generation.');
                }

                $cacheKey = OwnerAdmission::resolve($this->keys, KbCacheKey::class)->resolve(
                    topicKey: $topicKey,
                    scopeIds: $context->scopeIds,
                    studentAge: $context->studentAge,
                    generation: $generation,
                );
                $cached = ($this->cache ?: Cache::store('tenant'))->get($cacheKey);
            } catch (Throwable) {
                $cacheKey = null;
            }
        }

        $hydrated = null;
        if (is_array($cached) && isset($cached['authority'])) {
            try {
                $hydrated = $this->hydrate($cached);
            } catch (Throwable) {
                // Malformed or old cached data is rebuilt through the owning resolver.
            }
        }
        // SQL authority failures must propagate, never be swallowed as cache misses or stale-cache permission.
        if ($hydrated !== null && $hydrated->entries !== []
            && $this->authority($topicId, $context, $hydrated) === $cached['authority']) {
            return $hydrated;
        }

        $resolution = OwnerAdmission::resolve($this->inner, KbResolverPort::class)->resolve(topicId: $topicId, context: $context);
        $authority = $this->authority($topicId, $context, $resolution);
        if ($authority === null) {
            // A withdrawal/replacement committed during the inner read. Re-resolve once, then fail closed.
            $resolution = OwnerAdmission::resolve($this->inner, KbResolverPort::class)->resolve(topicId: $topicId, context: $context);
            $authority = $this->authority($topicId, $context, $resolution);
            if ($authority === null) {
                return new KbResolution(entries: []);
            }
        }

        // A temporarily denied source can become eligible again without a new entry publication.
        if ($cacheKey !== null && $resolution->entries !== []) {
            try {
                ($this->cache ?: Cache::store('tenant'))->put(key: $cacheKey, value: $this->dehydrate($resolution, $authority), ttl: KbCacheKey::TTL);
            } catch (Throwable) {
                // Cache outage: resolver remains authoritative.
            }
        }

        return $resolution;
    }

    /** @return array<string, string>|null */
    private function authority(string $topicId, KbContext $context, KbResolution $resolution): ?array
    {
        $current = app(KbCandidateQuery::class)->publishedForTopic($topicId, $context->studentAge, $context->scopeIds['school'] ?? null)->keyBy('id');
        $authority = [];
        foreach ($resolution->entries as $resolved) {
            $entry = $current->get($resolved->entryId);
            if ($entry === null || $entry->content !== $resolved->content) {
                return null;
            }
            $authority[$entry->id] = $entry->published_basis_id.':'.$entry->material_revision;
        }

        return $authority;
    }

    /** @param array<string, string> $authority @return array{entries: list<array<string, mixed>>, authority: array<string, string>} */
    private function dehydrate(KbResolution $resolution, array $authority): array
    {
        return [
            'authority' => $authority,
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
