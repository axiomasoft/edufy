<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Identity;

use Contingent\Contracts\SchoolMembershipReader;

/** @deprecated Use the school owner's public contract. */
class_alias(SchoolMembershipReader::class, __NAMESPACE__.'\\SchoolMembershipReader');
