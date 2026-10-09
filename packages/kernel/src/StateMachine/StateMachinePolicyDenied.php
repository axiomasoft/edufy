<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use LogicException;

/** Internal marker used to persist policy-denial audits after a transition rolls back. */
final class StateMachinePolicyDenied extends LogicException {}
