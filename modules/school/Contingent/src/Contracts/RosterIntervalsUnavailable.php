<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use DomainException;

/** Non-payload reason; never includes a student ID or an enrollment row. */
final class RosterIntervalsUnavailable extends DomainException {}
