<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\ErasureReviewSource;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: platform capability is not available in the ai service until pending:D2.1; every call throws before any SQL/IO. */
final class PlatformErasureReviewSource implements ErasureReviewSource
{
    public function requests(string $studentId): array
    {
        throw new CapabilityUnavailable('ai.platform.erasure_review_source.requests', 'platform', 'pending:ai.platform.erasure_review_source.requests');
    }
}
