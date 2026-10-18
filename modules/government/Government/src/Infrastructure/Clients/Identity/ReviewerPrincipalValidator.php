<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Identity;

use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Government\Application\Ports\Identity\ReviewerPrincipalValidator as ReviewerPrincipal;
use Government\Application\Vetting\ReviewerActorContext;
use Government\Application\Vetting\VettingOwnerReads;
use SensitiveParameter;

final readonly class ReviewerPrincipalValidator implements ReviewerPrincipal
{
    public function __construct(private WireClient $identity) {}

    public function validate(#[SensitiveParameter] ReviewerActorContext $context): array
    {
        $g = $this->observe($context->government(), 'government');
        $f = $this->observe($context->files(), 'files');
        if ($g['account_id'] !== $f['account_id'] || $g['principal_revision'] !== $f['principal_revision']
            || strtotime($g['expires_at']) <= time() || strtotime($f['expires_at']) <= time()) {
            throw new WireException(ErrorCode::Forbidden);
        }

        // Both independent expiries constrain the invocation, including a shorter-lived F.
        $g['expires_at'] = min($g['expires_at'], $f['expires_at']);

        return $g;
    }

    private function observe(#[SensitiveParameter] ?string $credential, string $audience): array
    {
        VettingOwnerReads::outsideTransaction();
        if ($credential === null || $credential === '') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $result = $this->identity->call('identity.principals.validate', ['audience' => $audience],
            new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'], $credential));
        if (! $result->ok()) {
            throw new WireException($result->error === ErrorCode::Forbidden ? ErrorCode::Forbidden : ErrorCode::Unavailable);
        }
        $facts = $result->data['result'] ?? null;
        if (! is_array($facts) || ! is_string($facts['account_id'] ?? null) || ! is_int($facts['principal_revision'] ?? null)
            || ! is_int($facts['session_revision'] ?? null) || ! is_string($facts['expires_at'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $facts['expires_at']) !== 1) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $expiry = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $facts['expires_at'], new \DateTimeZone('UTC'));
        if ($expiry === false || $expiry->format('Y-m-d\TH:i:s\Z') !== $facts['expires_at'] || $expiry->getTimestamp() <= time()) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $facts;
    }
}
