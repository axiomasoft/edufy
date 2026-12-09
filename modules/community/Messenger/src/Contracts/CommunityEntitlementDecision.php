<?php

declare(strict_types=1);

namespace Messenger\Contracts;

/** One feature decision in commerce.entitlements.check_many. */
final readonly class CommunityEntitlementDecision
{
    public const string MESSENGER = 'community.messenger';

    public const string SOCIAL = 'community.social';

    public const string UNAVAILABLE = 'tariff.commerce_unavailable';

    public const string REQUIRED = 'tariff.entitlement_required';

    /** @param array<string, mixed> $evaluated_attributes */
    public function __construct(
        public string $outcome,
        public string $reason,
        public array $evaluated_attributes = [],
        public ?string $meter_policy_ref = null,
    ) {}

    public function allows(string $attribute): bool
    {
        return $this->outcome === 'allow' && ($this->evaluated_attributes[$attribute] ?? null) === true;
    }

    public function denialReason(): string
    {
        return $this->reason === self::UNAVAILABLE ? self::UNAVAILABLE : self::REQUIRED;
    }
}
