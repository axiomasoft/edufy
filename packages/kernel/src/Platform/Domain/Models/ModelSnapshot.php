<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ModelSnapshot
{
    /**
     * @return array<string, mixed>
     */
    public static function encode(Model $model): array
    {
        $snapshot = [];
        foreach ($model->attributesToArray() as $key => $value) {
            $snapshot[$key] = $value;
        }

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    public static function encodeRaw(Model $model): array
    {
        $snapshot = [];
        foreach ($model->getRawOriginal() as $key => $value) {
            $snapshot[$key] = $value;
        }

        return $snapshot;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @return array<string, mixed>
     */
    public static function assertStringKeys(array $data): array
    {
        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                throw new LogicException('Snapshot keys must be strings.');
            }
        }

        return $data;
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    public static function stringList(iterable $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new LogicException('Expected string identifier.');
            }
            $ids[] = $value;
        }

        return $ids;
    }

    public static function scalarKeyString(Model $model): string
    {
        $key = $model->getKey();
        if (! is_string($key) && ! is_int($key)) {
            throw new LogicException('Expected scalar model key.');
        }

        return (string) $key;
    }

    /**
     * @return numeric-string
     */
    public static function numericString(string|int|float $amount, int $scale = 4): string
    {
        if (! is_numeric((string) $amount)) {
            throw new LogicException('Expected numeric amount.');
        }

        $formatted = number_format((float) $amount, $scale, '.', '');

        return $formatted;
    }

    public static function intValue(mixed $value, string $message = 'Expected integer.'): int
    {
        if (! is_int($value)) {
            throw new LogicException($message);
        }

        return $value;
    }

    public static function stringValue(mixed $value, string $message = 'Expected string.'): string
    {
        if (! is_string($value)) {
            throw new LogicException($message);
        }

        return $value;
    }

    public static function intFromScalar(mixed $value, string $message = 'Expected integer scalar.'): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new LogicException($message);
    }

    /**
     * @return numeric-string
     */
    public static function numericFromScalar(mixed $value, int $scale = 4, string $message = 'Expected numeric scalar.'): string
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return self::numericString((string) $value, $scale);
        }

        throw new LogicException($message);
    }
}
