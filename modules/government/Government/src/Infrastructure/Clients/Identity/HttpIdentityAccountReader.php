<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Identity;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;

/**
 * Online Identity facts for ministry vetting (identity.principal.resolve, identity.global_grants.holders platform.administer).
 * Ids and booleans only; an unanswered or malformed read fails closed with CapabilityUnavailable, so vetting never
 * creates or approves a verification on doubt.
 */
final readonly class HttpIdentityAccountReader implements AccountReader, PlatformAdministratorDirectory
{
    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function exists(string $userId): bool
    {
        return $this->principal($userId, 'account_reader.exists')['exists'];
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return $this->principal($userId, 'account_reader.is_platform_administrator')['platform_administrator'];
    }

    public function administratorIds(): array
    {
        $ids = [];
        $after = null;
        do {
            $page = $this->read('global_grants.holders', ['permission' => 'platform.administer', 'panel_id' => null, 'after_id' => $after, 'limit' => 500]);
            if (! is_array($page) || ! is_array($page['actor_ids'] ?? null) || array_filter($page['actor_ids'], static fn (mixed $id): bool => ! is_string($id)) !== []
                || ! (($page['next_after_id'] ?? null) === null || is_string($page['next_after_id']))) {
                throw $this->unavailable('global_grants.holders', 'contract_violation');
            }
            array_push($ids, ...array_values($page['actor_ids']));
            $after = $page['next_after_id'];
        } while ($after !== null);

        return $ids;
    }

    /** @return array{exists: bool, platform_administrator: bool} */
    private function principal(string $userId, string $purpose): array
    {
        $data = $this->read('principal.resolve', ['account_ids' => [$userId]]);
        $row = is_array($data) && is_array($data['accounts'] ?? null) && count($data['accounts']) === 1 ? $data['accounts'][0] : null;
        if (! is_array($row) || ($row['account_id'] ?? null) !== $userId || ! is_bool($row['exists'] ?? null) || ! is_bool($row['platform_administrator'] ?? null)) {
            throw $this->unavailable($purpose, 'contract_violation');
        }

        return $row;
    }

    /** @param array<string, mixed> $payload */
    private function read(string $operation, array $payload): mixed
    {
        $result = $this->client->call('identity.'.$operation, $payload, ($this->context)($operation));
        if (! $result->ok() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($operation, ($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $result->data['result'];
    }

    private function unavailable(string $operation, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('government.identity.'.$operation, 'identity', 'wire:'.$reason);
    }
}
