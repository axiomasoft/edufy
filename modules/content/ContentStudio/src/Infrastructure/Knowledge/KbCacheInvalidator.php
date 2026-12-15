<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use ContentStudio\Application\Ports\Knowledge\KbCacheInvalidatorPort;
use ContentStudio\Application\Ports\Knowledge\KbWithdrawalCache;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class KbCacheInvalidator implements KbCacheInvalidatorPort, KbWithdrawalCache
{
    public function __construct(
        private ?Repository $cache,
        private KbCacheKey $keys,
    ) {}

    public function touchTopic(string $topicId): void
    {
        $topicKey = $this->keys->topic(topicId: $topicId);

        OwnerAdmission::require('content.infrastructure.knowledge.kbcacheinvalidator.touchTopic');
        DB::afterCommit(function () use ($topicKey): void {
            $this->bumpGeneration(topicKey: $topicKey);
        });
    }

    public function touchTopicInTransaction(string $topicId): void
    {
        $this->bumpGeneration(topicKey: $this->keys->topic(topicId: $topicId));
    }

    /** Withdrawal stays available while interactive publication/read helper admissions remain closed. */
    public function afterWithdrawal(string $topicId): void
    {
        $topicKey = $this->keys->topic($topicId);
        DB::afterCommit(fn () => $this->bumpGeneration($topicKey));
    }

    private function bumpGeneration(string $topicKey): void
    {
        try {
            $cache = $this->cache ?? Cache::store('central');
            $cache->put(key: $topicKey.':generation', value: (string) Str::uuid7(), ttl: KbCacheKey::TTL * 2);
        } catch (Throwable) {
            // Cache outage: TTL preserves eventual consistency.
        }
    }
}
