<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billium\Core\Data\Runtime\FinancialAdmissionToken;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Data\Runtime\VerifiedProcessAdmission;
use Billium\Core\Enums\Runtime\FinancialMode;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use LogicException;

/** The control plane atomically replaces the mounted, signed process lease on rotation/revocation. */
final class FinancialSessionAuthorityClient
{
    public function __construct(private readonly DatabaseManager $databases) {}

    /** Returns a verified lease only at Tx0. A signature covers the exact base64 payload bytes. */
    public function read(string $installation, string $seller, string $environment, string $actor): ?array
    {
        foreach ($this->databases->getConnections() as $db) {
            if ($db->transactionLevel() !== 0 || ($db->getRawPdo() instanceof \PDO && $db->getRawPdo()->inTransaction())) {
                throw new LogicException('Financial evidence acquisition requires Tx0');
            }
        }
        $config = config('edufy-billing-host.financial_session_authority');
        $directory = $config['directory'];
        if ($config['claims_source'] !== 'file_secrets' || ! is_file($directory.'/financial-session.json')) {
            return null;
        }
        $keyName = $config['signing_key_secret'];
        if (! preg_match('/\A[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\z/', $keyName)) {
            throw new LogicException('Invalid financial admission secret name');
        }
        $key = is_readable($directory.'/'.$keyName) ? rtrim(file_get_contents($directory.'/'.$keyName), "\r\n") : '';
        $envelope = json_decode(file_get_contents($directory.'/financial-session.json'), true, flags: JSON_THROW_ON_ERROR);
        $payload = $envelope['payload'] ?? null;
        if (strlen($key) < 32 || ! is_string($payload) || ! is_string($envelope['signature'] ?? null)
            || ! hash_equals(hash_hmac('sha256', $payload, $key), $envelope['signature'])) {
            throw new LogicException('Invalid financial admission signature');
        }
        $decoded = base64_decode($payload, true);
        if ($decoded === false) {
            throw new LogicException('Invalid financial admission payload');
        }
        $claims = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        $now = time();
        if ($claims['installationRef'] !== $installation || $claims['environment'] !== $environment
            || $claims['actorRef'] !== $actor || $claims['sellerRef'] !== $seller
            || $claims['audience'] !== 'billium.financial_session.v1' || $claims['status'] !== 'active'
            || $claims['deploymentGeneration'] !== $config['deployment_generation']
            || $claims['attachmentGeneration'] !== $config['attachment_generation']
            || $claims['authorityEpoch'] !== $config['authority_epoch']
            || $claims['ownerSessionRef'] !== $config['owner_session_ref'] || $claims['processRef'] !== $config['process_ref']
            || ! is_int($claims['issuedAt']) || ! is_int($claims['expiresAt'])
            || $claims['issuedAt'] > $now || $claims['expiresAt'] <= $now
            || min(300, $config['token_ttl_seconds']) < $claims['expiresAt'] - $claims['issuedAt']
            || in_array($claims['nonce'], $claims['revokedNonces'], true)) {
            throw new LogicException('Financial process lease is stale, revoked or outside scope');
        }
        $modes = array_map(FinancialMode::from(...), $claims['permittedModes']);
        foreach ($modes as $mode) {
            if (! $mode->financial() || ! in_array($mode->value, $config['permitted_modes'], true)) {
                throw new LogicException('Unauthorized financial mode');
            }
        }
        $token = new FinancialAdmissionToken($installation, $claims['ownerSessionRef'], $claims['deploymentGeneration'],
            $claims['attachmentGeneration'], $claims['authorityEpoch'], $modes, $claims['processRef'],
            new DateTimeImmutable('@'.$claims['expiresAt']), $claims['nonce']);
        $scopes = array_map(static fn (array $s) => new FinancialScope(...$s), $claims['scopes']);
        foreach ($scopes as $scope) {
            if ($scope->installationRef !== $installation || $scope->sellerRef !== $seller || $scope->environment !== $environment) {
                throw new LogicException('Foreign financial process scope');
            }
        }

        return [$claims, new VerifiedProcessAdmission($token, $claims['audience'], $scopes,
            $claims['issuerRef'], 'sha256:'.hash('sha256', $payload), new DateTimeImmutable)];
    }
}
