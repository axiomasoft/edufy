<?php

declare(strict_types=1);

namespace Contingent\Application\Support;

use LogicException;

final class TypedArray
{
    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key, string $message = 'Требуется строковый идентификатор.'): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            throw new LogicException($message);
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    public static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public static function dateYmd(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new LogicException('Нужна дата YYYY-MM-DD.');
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function dateFromPayload(array $data, string $key = 'transitioned_at'): string
    {
        return self::dateYmd($data[$key] ?? null);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function uniqueSortedStrings(array $values): array
    {
        $ids = array_unique($values);
        sort($ids);

        return $ids;
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    public static function stringList(iterable $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $ids[] = $value;

                continue;
            }
            if (is_int($value)) {
                $ids[] = (string) $value;
            }
        }

        return $ids;
    }
}
