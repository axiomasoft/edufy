<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DomainException;

/** Stable non-payload reason contract for unavailable context snapshots. */
class ContextSnapshotUnavailableException extends DomainException {}
