<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

use Illuminate\Auth\Access\AuthorizationException;

class InsufficientSegmentEvidenceException extends AuthorizationException {}
