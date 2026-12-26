<?php

declare(strict_types=1);

namespace Billing\Domain;

use Billing\Contracts\PaymentMorphTypes;

/**
 * Persisted customer/holder morph values written by the legacy monolith (owner model FQCNs, no morph map).
 * kept as stable strings so Billing does not load foreign School/User models; owner IDs are verified via ports.
 */
final class LegacyMorphTypes
{
    public const string SCHOOL = PaymentMorphTypes::SCHOOL;

    public const string USER = PaymentMorphTypes::USER;
}
