<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Identity;

use Contingent\Contracts\SchoolMembershipData;

/** @deprecated Use the school owner's public contract. */
class_alias(SchoolMembershipData::class, __NAMESPACE__.'\\SchoolMembershipData');
