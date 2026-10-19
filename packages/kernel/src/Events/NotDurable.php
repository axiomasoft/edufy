<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

/** A command or prescreen veto. It is not a committed fact and must not enter the outbox. */
interface NotDurable {}
