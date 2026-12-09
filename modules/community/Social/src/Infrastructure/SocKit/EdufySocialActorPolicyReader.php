<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Audience\Data\ActionRequest;

interface EdufySocialActorPolicyReader
{
    public function resolve(ActionRequest $request): EdufySocialActorPolicySnapshot;
}
