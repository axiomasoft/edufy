<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Context;

use AgenTools\Schema\Canonicalizer;
use Illuminate\Contracts\Cache\Repository;
use SensitiveParameter;

/**
 * @phpstan-type Source array{source_id:string, source_rev:int, max_emitted_rung:int}
 * @phpstan-type Context array{source_rev_set_digest:string, layer_stack_digest:string, assessment_state_rev:int,
 *     model_revision:string, compiler_version:string, hash_profile:string, locale:string, prefix_sha256:string}
 * @phpstan-type Membership array{tenant_scope:string, class_id:string, learner_scope:string, audience_role:string,
 *     audience_proof:string, revocation_epoch:int}
 */
final readonly class HmacPromptPrefixCache
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    private const string DIGEST = 'sha256:[0-9a-f]{64}';

    private const string CACHE_SEMANTICS_CLASS = 'KnowKit\\ContextCompilers\\Domain\\CacheSemantics';

    public function __construct(
        private \BackedEnum|\UnitEnum $semantics,
        private Repository $cache,
        private Canonicalizer $jcs,
    ) {}

    /**
     * The owner reauthorizes membership and supplies the current proof and monotonic
     * epoch on every operation. A transfer or withdrawal advances that epoch at source.
     *
     * @param  Context  $context
     * @param  callable(): ?Membership  $authorize
     * @param  callable(string, int): ?int  $grantedRung  Current ceiling for this exact source revision.
     */
    public function get(#[SensitiveParameter] string $tenantSecret, array $context, callable $authorize,
        callable $grantedRung): ?string
    {
        $key = $this->key($tenantSecret, $context, $authorize);
        if ($key === null) {
            return null;
        }
        $entry = $this->cache->get($key);
        if (! is_array($entry) || ! is_string($entry['prefix'] ?? null)
            || self::digest($entry['prefix']) !== $context['prefix_sha256']
            || ! $this->permitted($entry['sources'] ?? null, $grantedRung)) {
            return null;
        }

        return $entry['prefix'];
    }

    /**
     * @param  Context  $context
     * @param  callable(): ?Membership  $authorize
     * @param  callable(string, int): ?int  $grantedRung
     * @param  list<Source>  $sources
     */
    public function put(#[SensitiveParameter] string $tenantSecret, array $context, callable $authorize,
        callable $grantedRung, #[SensitiveParameter] string $prefix, array $sources): bool
    {
        $key = $this->key($tenantSecret, $context, $authorize);
        if ($key === null || self::digest($prefix) !== $context['prefix_sha256']
            || ! $this->permitted($sources, $grantedRung)) {
            return false;
        }

        return $this->cache->put($key, ['prefix' => $prefix, 'sources' => $sources], 300);
    }

    /**
     * @param  Context  $context
     * @param  callable(): ?Membership  $authorize
     */
    private function key(#[SensitiveParameter] string $secret, array $context, callable $authorize): ?string
    {
        if (! enum_exists(self::CACHE_SEMANTICS_CLASS)
            || $this->semantics !== constant(self::CACHE_SEMANTICS_CLASS.'::LocalRadixPrefix')
            || $secret === '') {
            return null;
        }
        $member = $authorize();
        if ($member === null || ! in_array($member['audience_role'], ['student', 'teacher', 'parent'], true)
            || trim($member['audience_proof']) === ''
            || ! preg_match('/^(school|private):'.self::UUID.'$/D', $member['tenant_scope'])
            || ! preg_match('/^(none|'.self::UUID.')$/D', $member['class_id'])
            || ! preg_match('/^(learner:'.self::UUID.'|agnostic_proof:'.self::DIGEST.')$/D', $member['learner_scope'])
            || trim($context['model_revision']) === '' || trim($context['compiler_version']) === ''
            || trim($context['locale']) === '' || $context['hash_profile'] !== 'rfc8785-v1'
            || ! self::validRevision($member['revocation_epoch']) || ! self::validRevision($context['assessment_state_rev'])) {
            return null;
        }
        foreach ([$context['source_rev_set_digest'], $context['layer_stack_digest'], $context['prefix_sha256']] as $digest) {
            if (! preg_match('/^'.self::DIGEST.'$/D', $digest)) {
                return null;
            }
        }
        $proof = $this->jcs->canonicalize([
            'audience_proof' => $member['audience_proof'],
            'audience_role' => $member['audience_role'],
        ]);
        $tuple = [
            'tenant_scope' => $member['tenant_scope'],
            'class_id' => $member['class_id'],
            'audience_proof_hash' => self::digest($proof),
            'revocation_epoch' => $member['revocation_epoch'],
            'source_rev_set_digest' => $context['source_rev_set_digest'],
            'layer_stack_digest' => $context['layer_stack_digest'],
            'assessment_state_rev' => $context['assessment_state_rev'],
            'model_revision' => $context['model_revision'],
            'compiler_version' => $context['compiler_version'],
            'hash_profile' => $context['hash_profile'],
            'locale' => $context['locale'],
            'learner_scope' => $member['learner_scope'],
            'prefix_sha256' => $context['prefix_sha256'],
        ];

        return hash_hmac('sha256', $this->jcs->canonicalize($tuple), $secret);
    }

    /** @param callable(string, int): ?int $grantedRung */
    private function permitted(mixed $sources, callable $grantedRung): bool
    {
        if (! is_array($sources) || ! array_is_list($sources) || $sources === []) {
            return false;
        }
        foreach ($sources as $source) {
            if (! is_array($source) || ! is_string($source['source_id'] ?? null) || trim($source['source_id']) === ''
                || ! is_int($source['source_rev'] ?? null) || $source['source_rev'] < 1
                || ! is_int($source['max_emitted_rung'] ?? null) || $source['max_emitted_rung'] < 0) {
                return false;
            }
            $ceiling = $grantedRung($source['source_id'], $source['source_rev']);
            if (! is_int($ceiling) || $ceiling > 3 || $source['max_emitted_rung'] > $ceiling) {
                return false;
            }
        }

        return true;
    }

    /** Avoid distinct integer revisions rounding to the same JCS number. */
    private static function validRevision(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 9007199254740991;
    }

    private static function digest(string $value): string
    {
        return 'sha256:'.hash('sha256', $value);
    }
}
