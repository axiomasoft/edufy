<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\ErasureReviewSource;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformErasureReviewSource implements ErasureReviewSource
{
    public function requests(string $studentId): array
    {
        throw new CapabilityUnavailable('ai.platform.erasure_review_source.requests', 'platform', 'pending:ai.platform.erasure_review_source.requests');
    }
}
