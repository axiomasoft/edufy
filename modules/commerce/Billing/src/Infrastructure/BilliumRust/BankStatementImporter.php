<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DomainException;

/** 1CClientBankExchange statement parser with integer kopeck validation. */
final class BankStatementImporter
{
    /** @return list<array<string, mixed>> */
    public function parse(string $bytes): array
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1251');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($bytes));
        if (! is_array($lines) || ltrim((string) array_shift($lines), "\xEF\xBB\xBF") !== '1CClientBankExchange' || array_pop($lines) !== 'КонецФайла') {
            throw new DomainException('Incomplete 1CClientBankExchange file');
        }
        $records = [];
        $row = null;
        foreach ($lines as $line) {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            if ($key === 'СекцияДокумент') {
                if ($row !== null) {
                    throw new DomainException('Unclosed bank document');
                }
                $row = ['type' => $value];
            } elseif ($key === 'КонецДокумента') {
                if ($row === null) {
                    throw new DomainException('Malformed bank document');
                }
                if (($row['ДатаПоступило'] ?? '') !== '' && $row['type'] === 'Платежное поручение') {
                    foreach (['Номер', 'Дата', 'Сумма', 'ПлательщикИНН', 'ПолучательСчет', 'НазначениеПлатежа'] as $field) {
                        if (($row[$field] ?? '') === '') {
                            throw new DomainException('Incomplete posted bank transfer');
                        }
                    }
                    $normalized = str_replace(',', '.', trim((string) $row['Сумма']));
                    if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $normalized, $m) !== 1) {
                        throw new DomainException('Invalid bank transfer amount');
                    }
                    $row['amount_minor'] = ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
                    $row['currency'] = 'RUB';
                    $row['documentId'] = $row['ДокументИдентификатор'] ?? $row['Дата'].'/'.$row['Номер'];
                    $records[] = $row;
                }
                $row = null;
            } elseif ($row !== null && $key !== '') {
                if (array_key_exists($key, $row)) {
                    throw new DomainException('Ambiguous bank document field');
                }
                $row[$key] = $value;
            }
        }
        if ($row !== null) {
            throw new DomainException('Truncated bank document');
        }

        return $records;
    }
}
