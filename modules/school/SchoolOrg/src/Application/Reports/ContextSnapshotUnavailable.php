<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\ContextSnapshotUnavailableException;

/** Stable non-payload reason. SQL/outage failures propagate and never reuse an earlier positive. */
final class ContextSnapshotUnavailable extends ContextSnapshotUnavailableException {}
