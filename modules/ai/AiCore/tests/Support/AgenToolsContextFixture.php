<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Context\ContextBlock;
use AgenToolsPlatform\Core\Context\ContextPlan;
use AgenToolsPlatform\Core\Context\ContextTarget;
use AgenToolsPlatform\Core\Context\DeploymentAccess;
use AgenToolsPlatform\Core\Context\TokenCounter;
use AgenToolsPlatform\Core\Profiles\BundleRef;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;

/** Explicit policy/counting fixtures for consumer qualification, never a model or owner-authorization claim. */
final class AgenToolsContextFixture implements ContextAccess, DeploymentAccess
{
    public const SCHOOL = '01920000-0000-7000-8000-000000000001';

    public const ACTOR = '01920000-0000-7000-8000-000000000002';

    public bool $evidenceAllowed = true;

    public function permits(ExecutionContext|ContextPlan $context, ContextBlock|ContextTarget $block, ?UtcInstant $now = null): bool
    {
        return $block instanceof ContextTarget || $block->kind !== 'evidence' || $this->evidenceAllowed;
    }

    public static function context(): ExecutionContext
    {
        $tenant = new TenantId(self::SCHOOL);
        $host = new class implements HostAuthorization
        {
            public function authorize(SessionId $session, string $purpose): HostIdentity
            {
                return new HostIdentity($session->tenant, new Ref($session->tenant, AgenToolsContextFixture::ACTOR), null,
                    new Ref($session->tenant, 'fixture-current-authority'), 'fixture-v1');
            }
        };

        return ExecutionContext::fromHost($host, new SessionId($tenant, 'fixture-session'), 'lesson.read', new Correlation('fixture-trace', 'fixture-request'));
    }

    public static function blocks(CanonicalHasher $hasher): array
    {
        $tenant = new TenantId(self::SCHOOL);
        $blocks = [];
        foreach (['policy' => 'Ask questions; keep child safety rules.', 'input' => 'Помоги понять дроби.'] as $kind => $text) {
            $ref = new Ref($tenant, $kind);
            $blocks[] = new ContextBlock($ref, $kind, $ref, '1', new Ref($tenant, 'ai'),
                $kind === 'policy' ? 'policy' : 'untrusted', 'restricted', 'lesson.read', $ref, $text,
                new UtcInstant('2026-11-04T16:00:00Z'), true, 100, $hasher);
        }

        return $blocks;
    }

    public static function bundle(CanonicalHasher $hasher): BundleRef
    {
        $tenant = new TenantId(self::SCHOOL);

        return new BundleRef(new Ref($tenant, 'fixture-profile'), 1, $hasher->hash($tenant, 'fixture-profile', ['version' => 1]));
    }

    public static function counter(Ref $deployment): TokenCounter
    {
        return new class($deployment) implements TokenCounter
        {
            public function __construct(private readonly Ref $ref) {}

            public function deployment(): Ref
            {
                return $this->ref;
            }

            public function version(): string
            {
                return 'fixture-bytes-v1';
            }

            public function confidence(): string
            {
                return 'conservative';
            }

            public function count(string $rendered): int
            {
                return strlen($rendered);
            }
        };
    }
}
