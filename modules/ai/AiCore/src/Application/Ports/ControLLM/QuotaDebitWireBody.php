<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use Edufy\Wire\Client\WireResult;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;

/** Pure wire result body extractor shared across Application and Infrastructure. */
final class QuotaDebitWireBody
{
    public static function body(WireResult $result): array
    {
        if (! $result->ok() || $result->pending() || ! is_array($result->data['result'] ?? null)) {
            throw new WireException($result->error ?? ErrorCode::Unavailable);
        }

        return $result->data['result'];
    }
}
