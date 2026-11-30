<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

interface ActorSegmentResolver
{
    public function resolve(ActorSegmentRequest $req): ResolvedActorSegment;
}
