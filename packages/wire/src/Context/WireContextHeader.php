<?php

declare(strict_types=1);

namespace Edufy\Wire\Context;

use InvalidArgumentException;

final class WireContextHeader
{
    public const string HEADER_NAME = 'X-Wire-Context';

    #[\NoDiscard]
    public static function encode(WireContext $context): string
    {
        $json = json_encode($context->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    #[\NoDiscard]
    public static function decode(string $headerValue): WireContext
    {
        $padded = strtr($headerValue, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            throw new InvalidArgumentException('Invalid base64url WireContext header.');
        }
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new InvalidArgumentException('WireContext header must decode to a JSON object.');
        }
        $assoc = [];
        foreach ($data as $k => $v) {
            if (! is_string($k)) {
                throw new InvalidArgumentException('WireContext header keys must be strings.');
            }
            $assoc[$k] = $v;
        }

        return WireContext::fromArray($assoc);
    }
}
