<?php

declare(strict_types=1);

namespace Billing\Application\Webhooks;

use RuntimeException;

final class RetryableWebhookException extends RuntimeException {}
