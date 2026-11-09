<?php

declare(strict_types=1);

namespace Edufy\Wire;

use LogicException;

/** Fail-closed configuration refusal (e.g. plaintext/fake credentials or plain HTTP in production). Never carries the secret. */
final class WireConfigurationError extends LogicException {}
