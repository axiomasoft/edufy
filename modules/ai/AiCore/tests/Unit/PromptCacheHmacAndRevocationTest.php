<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AgenTools\Schema\Canonicalizer;
use AiCore\Infrastructure\Context\HmacPromptPrefixCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as Cache;
use KnowKit\ContextCompilers\Domain\CacheSemantics;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/KnowKitSummaryOnlyFiveInvariantsTest.php';

final class PromptCacheHmacAndRevocationTest extends TestCase
{
    use LoadsKnowKit;

    private const string SECRET = 'tenant-secret';

    private const string KEY = '8f23595abd38c4d65212d9946f11ba390ff4f83f4d417a1082a5d464f52a01a9';

    private const array SOURCES = [
        ['source_id' => 'A7:2', 'source_rev' => 7, 'max_emitted_rung' => 1],
        ['source_id' => 'key', 'source_rev' => 2, 'max_emitted_rung' => 3],
    ];

    private array $membership = [
        'tenant_scope' => 'school:11111111-1111-4111-8111-111111111111',
        'class_id' => '22222222-2222-4222-8222-222222222222',
        'learner_scope' => 'learner:33333333-3333-4333-8333-333333333333',
        'audience_role' => 'teacher', 'audience_proof' => 'membership', 'revocation_epoch' => 42,
    ];

    private array $context;

    private Repository $store;

    private HmacPromptPrefixCache $cache;

    protected function setUp(): void
    {
        $this->context = [
            'source_rev_set_digest' => 'sha256:'.hash('sha256', 'A7:2'),
            'layer_stack_digest' => 'sha256:'.hash('sha256', 'layers'),
            'assessment_state_rev' => 7, 'model_revision' => 'model/1', 'compiler_version' => '1.0.0',
            'hash_profile' => 'rfc8785-v1', 'locale' => 'ru-RU', 'prefix_sha256' => 'sha256:'.hash('sha256', 'answer key'),
        ];
        $this->store = new Repository(new ArrayStore);
        $this->cache = new HmacPromptPrefixCache(CacheSemantics::LocalRadixPrefix, $this->store, new Canonicalizer);
    }

    private function warm(): void
    {
        self::assertTrue($this->cache->put(self::SECRET, $this->context, fn () => $this->membership,
            fn () => 3, 'answer key', self::SOURCES));
        self::assertSame('answer key', $this->read());
    }

    private function read(): ?string
    {
        return $this->cache->get(self::SECRET, $this->context, fn () => $this->membership, fn () => 3);
    }

    public function test_exact_jcs_hmac_and_role_isolation_with_otherwise_identical_proofs(): void
    {
        $this->warm();
        self::assertSame('answer key', $this->store->get(self::KEY)['prefix']);
        self::assertNull($this->cache->get('another-secret', $this->context, fn () => $this->membership, fn () => 3));
        foreach (['student', 'parent'] as $role) {
            $this->membership['audience_role'] = $role;
            self::assertNull($this->read());
        }
    }

    public function test_private_owners_do_not_share_a_null_school_bucket(): void
    {
        $this->membership['class_id'] = 'none';
        $this->membership['tenant_scope'] = 'private:11111111-1111-4111-8111-111111111111';
        $this->warm();
        $this->membership['tenant_scope'] = 'private:22222222-2222-4222-8222-222222222222';
        self::assertNull($this->read());
        $this->membership['tenant_scope'] = 'private:';
        self::assertNull($this->read());
    }

    public function test_exam_transition_class_transfer_and_withdrawal_miss_even_while_entry_exists(): void
    {
        $this->warm();
        $this->context['assessment_state_rev']++;
        self::assertNull($this->read());
        $this->context['assessment_state_rev']--;
        $class = $this->membership['class_id'];
        $this->membership['class_id'] = '44444444-4444-4444-8444-444444444444';
        self::assertNull($this->read());
        $this->membership['class_id'] = $class;
        $this->membership['audience_proof'] = 'updated';
        self::assertNull($this->read());
        $this->membership['audience_proof'] = 'membership';
        $this->membership['revocation_epoch']++;
        self::assertNull($this->read());
        self::assertTrue($this->store->has(self::KEY));
    }

    public function test_membership_precedes_lookup_and_every_revision_is_rechecked_after_a_hit(): void
    {
        $this->warm();
        $events = [];
        $store = $this->createMock(Cache::class);
        $store->expects(self::once())->method('get')->with(self::KEY)->willReturnCallback(function () use (&$events) {
            $events[] = 'lookup';

            return $this->store->get(self::KEY);
        });
        $cache = new HmacPromptPrefixCache(CacheSemantics::LocalRadixPrefix, $store, new Canonicalizer);
        $grant = static function (string $id, int $rev) use (&$events): int {
            $events[] = [$id, $rev];

            return 1;
        };
        self::assertNull($cache->get(self::SECRET, $this->context, fn () => null, $grant));
        self::assertNull($cache->get(self::SECRET, $this->context, function () use (&$events) {
            $events[] = 'authorize';

            return $this->membership;
        }, $grant));
        self::assertSame(['authorize', 'lookup', ['A7:2', 7], ['key', 2]], $events);
        self::assertNull($this->cache->get(self::SECRET, $this->context, fn () => $this->membership,
            fn (string $id, int $rev) => $id === 'A7:2' && $rev === 7 ? null : 3));
    }

    public function test_disabled_cache_invalid_provenance_and_excess_disclosure_are_never_reused(): void
    {
        $this->warm();
        $member = fn () => $this->membership;
        $off = new HmacPromptPrefixCache(CacheSemantics::CompactNoCache, $this->store, new Canonicalizer);
        self::assertNull($off->get(self::SECRET, $this->context, $member, fn () => 3));
        self::assertFalse($this->cache->put(self::SECRET, $this->context, $member, fn () => 1, 'answer key', self::SOURCES));
        self::assertFalse($this->cache->put(self::SECRET, $this->context, $member, fn () => 3, 'changed', self::SOURCES));
        $this->store->put(self::KEY, ['prefix' => 'answer key', 'sources' => []]);
        self::assertNull($this->read());
    }
}
