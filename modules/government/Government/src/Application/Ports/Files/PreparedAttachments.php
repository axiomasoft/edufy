<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

use Government\Application\Vetting\ReviewerActorContext;
use Government\Domain\Models\VettingApprovalIntent;
use SensitiveParameter;

/** @internal Files receipt preparation and observation, outside Government transactions. */
interface PreparedAttachments
{
    public function prepare(VettingApprovalIntent $intent, #[SensitiveParameter] ReviewerActorContext $actor, string $correlation): array;

    public function status(VettingApprovalIntent $intent, #[SensitiveParameter] ReviewerActorContext $actor, string $correlation): array;
}
