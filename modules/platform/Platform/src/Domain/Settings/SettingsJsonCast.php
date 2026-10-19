<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/** @implements CastsAttributes<mixed, mixed> */
final readonly class SettingsJsonCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value !== null && ! is_string($value)) {
            throw new \LogicException('JSON settings storage must contain encoded JSON.');
        }

        return $value === null ? null : self::decode(json: $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    public static function decode(string $json): mixed
    {
        $convert = function (mixed $node) use (&$convert): mixed {
            if ($node instanceof stdClass) {
                $properties = get_object_vars($node);
                if ($properties === [] || array_is_list($properties)) {
                    foreach ($properties as $property => $value) {
                        $node->{$property} = $convert($value);
                    }

                    return $node;
                }

                return array_map($convert, $properties);
            }

            return is_array($node) ? array_map($convert, $node) : $node;
        };

        return $convert(json_decode($json, flags: JSON_THROW_ON_ERROR));
    }
}
