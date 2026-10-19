<?php

declare(strict_types=1);

namespace SourceGateFixture;

use AbsentOwner\MissingService;

final class Controller
{
    public function __construct()
    {
        $GLOBALS['source_gate_effects']['constructor']++;
    }

    public function invoke(): void
    {
        $GLOBALS['source_gate_effects']['callback']++;
        new MissingService;
    }
}
