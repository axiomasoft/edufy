<?php

declare(strict_types=1);

namespace Edufy\Sdk\Operations;

use Edufy\Sdk\Attributes\RequiresEntitlement;
use InvalidArgumentException;

/**
 * Immutable verified execution context injected into operation handlers.
 *
 * Boundary fields are resolved from verified identity proof and never from user payloads (S11).
 * Monotonic clock readings are always supplied explicitly (S03).
 */
final readonly class OperationContext
{
    private const string IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:\-]{1,255}$/D';

    private const string TRACEPARENT_PATTERN = '/^00-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/D';

    /** @var list<string> */
    public array $licensedSlots;

    /** @var list<string> */
    public array $permissions;

    public OperationChannel $channel;

    /**
     * @param  list<string>  $licensedSlots
     * @param  list<string>  $permissions
     */
    public function __construct(
        public string $scopeType,
        public ?string $scopeId,
        public ?string $actorId,
        public ?string $activeRoleSlug,
        array $licensedSlots,
        array $permissions,
        public int $policyEpoch,
        public string $operationId,
        public ?string $idempotencyKey,
        public string $traceparent,
        public int $deadlineMonotonicNs,
        OperationChannel|string $channel,
        public ?string $callerService = null,
    ) {
        if ($scopeType === '' || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $scopeType) !== 1) {
            throw new InvalidArgumentException('OperationContext scopeType must be lowercase snake_case.');
        }
        if ($operationId === '') {
            throw new InvalidArgumentException('OperationContext operationId must be non-empty.');
        }
        if ($policyEpoch < 0) {
            throw new InvalidArgumentException('OperationContext policyEpoch must be >= 0.');
        }
        if ($idempotencyKey !== null && preg_match(self::IDEMPOTENCY_KEY_PATTERN, $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('OperationContext idempotencyKey must be 1..255 URL-safe characters.');
        }
        if (preg_match(self::TRACEPARENT_PATTERN, $traceparent) !== 1) {
            throw new InvalidArgumentException('OperationContext traceparent must be a valid W3C version-00 traceparent.');
        }
        if ($deadlineMonotonicNs <= 0) {
            throw new InvalidArgumentException('OperationContext deadlineMonotonicNs must be positive.');
        }
        $resolvedChannel = $channel instanceof OperationChannel
            ? $channel
            : OperationChannel::tryFrom($channel);
        if ($resolvedChannel === null) {
            throw new InvalidArgumentException('OperationContext channel must be rest|wire|mcp|in_process.');
        }
        $this->channel = $resolvedChannel;
        if ($callerService !== null && preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $callerService) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid callerService "%s".', $callerService));
        }
        if ($this->channel === OperationChannel::Wire && $callerService === null) {
            throw new InvalidArgumentException('OperationContext on wire channel requires callerService.');
        }

        $slots = self::canonicalList($licensedSlots);
        foreach ($slots as $slot) {
            if (preg_match(RequiresEntitlement::SLOT_PATTERN, $slot) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid entitlement slot "%s".', $slot));
            }
        }
        $this->licensedSlots = $slots;
        $this->permissions = self::canonicalList($permissions);
    }

    #[\NoDiscard]
    public function hasLicensedSlot(string $slot): bool
    {
        return in_array($slot, $this->licensedSlots, true);
    }

    #[\NoDiscard]
    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    #[\NoDiscard]
    public function remainingBudgetMs(int $nowMonotonicNs): int
    {
        if ($nowMonotonicNs < 0) {
            throw new InvalidArgumentException('Monotonic clock reading must be >= 0.');
        }
        $remainingNs = $this->deadlineMonotonicNs - $nowMonotonicNs;

        return $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
    }

    #[\NoDiscard]
    public function isExpired(int $nowMonotonicNs): bool
    {
        if ($nowMonotonicNs < 0) {
            throw new InvalidArgumentException('Monotonic clock reading must be >= 0.');
        }

        return $nowMonotonicNs >= $this->deadlineMonotonicNs;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function canonicalList(array $values): array
    {
        $unique = [];
        foreach ($values as $value) {
            if ($value === '') {
                throw new InvalidArgumentException('Context list entries must be non-empty strings.');
            }
            $unique[$value] = $value;
        }
        $list = array_values($unique);
        sort($list, SORT_STRING);

        return $list;
    }
}
