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
 * C2.1: online Identity facts for ministry vetting (identity.account_reader.*, identity.platform_administrator_directory.*).
 * Ids and booleans only; an unanswered or malformed read fails closed with CapabilityUnavailable, so vetting never
 * creates or approves a verification on doubt.
 */
final readonly class HttpIdentityAccountReader implements AccountReader, PlatformAdministratorDirectory
{
    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function notificationRecipientIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return $this->ids('account_reader.notification_recipient_ids', ['user_ids' => array_values(array_unique($userIds))]);
    }

    public function exists(string $userId): bool
    {
        return $this->bool('account_reader.exists', ['user_id' => $userId]);
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return $this->bool('account_reader.is_platform_administrator', ['user_id' => $userId]);
    }

    public function administratorIds(): array
    {
        return $this->ids('platform_administrator_directory.administrator_ids', []);
    }

    /** @param array<string, mixed> $payload */
    private function bool(string $operation, array $payload): bool
    {
        $value = $this->read($operation, $payload);
        if (! is_bool($value)) {
            throw $this->unavailable($operation, 'contract_violation');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function ids(string $operation, array $payload): array
    {
        $ids = $this->read($operation, $payload);
        if (! is_array($ids) || array_filter($ids, static fn (mixed $id): bool => ! is_string($id)) !== []) {
            throw $this->unavailable($operation, 'contract_violation');
        }

        return array_values($ids);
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
