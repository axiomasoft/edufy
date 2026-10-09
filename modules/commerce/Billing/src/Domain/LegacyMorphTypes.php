<?php

declare(strict_types=1);

namespace Billing\Domain;

/**
 * Persisted customer/holder morph values written by the legacy monolith (owner model FQCNs, no morph map).
 * A2.4: kept as stable strings so Billing does not load foreign School/User models; owner IDs are verified via ports.
 */
final class LegacyMorphTypes
{
    public const string SCHOOL = 'SchoolOrg\\Domain\\Models\\School';

    public const string USER = 'Identity\\Domain\\Models\\User';
}
