<?php

declare(strict_types=1);

namespace Billing\Contracts;

/** Persisted customer/holder morph strings written by the legacy monolith. */
final class PaymentMorphTypes
{
    public const string SCHOOL = 'SchoolOrg\\Domain\\Models\\School';

    public const string USER = 'Identity\\Domain\\Models\\User';
}
