<?php

declare(strict_types=1);

namespace Tutoring\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Tutoring\Application\Capabilities\LearningCapabilities;

/** C3.2: learning.capabilities.discover — reads no data, any scope. */
final readonly class CapabilityHandlers
{
    public function __construct(private LearningCapabilities $capabilities) {}

    public function discover(OperationRequest $request): HandlerResult
    {
        unset($request);

        return new HandlerResult(['result' => ['capabilities' => $this->capabilities->all()]]);
    }
}
