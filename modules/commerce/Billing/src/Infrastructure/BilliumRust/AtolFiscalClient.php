<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use SensitiveParameter;

/** Neutral ATOL Online v5 fiscal client (strictly Tx0, no PHP Billium dependencies). */
final readonly class AtolFiscalClient
{
    public function __construct(
        private ProviderHttpEgress $egress,
        private FiscalPolicyResolver $policy = new FiscalPolicyResolver,
        #[SensitiveParameter] private string $callbackKey = '',
    ) {}

    public function contractVersion(): string
    {
        return 'atol.v5';
    }

    /**
     * @param  array<string, mixed>  $document  Frozen legal document snapshot
     * @param  array<string, mixed>  $auth  ATOL merchant credentials (`atolLogin`, `atolPassword`, `atolGroup`, `companyEmail`, `paymentAddress`, `sno`, optional `callbackUrl`)
     * @param  array<string, mixed>  $basis  Optional correction basis (`correction_info`)
     * @return array{state: string, provider_receipt_id: ?string, fiscal_document_number: ?string}
     */
    public function registerReceipt(
        string $environment,
        string $externalId,
        string $receiptKind,
        int $amountMinor,
        string $currency,
        DateTimeImmutable $createdAt,
        array $document,
        array $auth,
        array $basis = [],
    ): array {
        TransactionGuard::assertTx0();
        if ($currency !== 'RUB' || $amountMinor <= 0 || ($document['status'] ?? null) !== 'issued'
            || ($document['currency'] ?? null) !== 'RUB' || (int) ($document['totalMinor'] ?? -1) !== $amountMinor) {
            throw new DomainException('Issued document does not cover the payment amount');
        }
        $correction = in_array($receiptKind, ['correction_sale', 'correction_refund'], true);
        $ffd = $this->policy->receipt($document);
        $items = [];
        foreach ($ffd['items'] as $line) {
            $price = $line['amount']['value'];
            $items[] = [
                'name' => $line['description'],
                'price' => $price,
                'sum' => bcround(bcmul($price, $line['quantity'], 12), 2),
                'quantity' => $line['quantity'],
                'measure' => 0,
                'payment_method' => $line['payment_mode'],
                'payment_object' => $line['payment_subject'] === 'commodity' ? 1 : 4,
                'vat' => ['type' => match ($line['vat_code']) {
                    1 => 'none', 2 => 'vat0', 3 => 'vat10', 4 => 'vat20', 7 => 'vat5', 8 => 'vat7', 11 => 'vat22',
                }],
            ];
        }
        $amountDecimal = bcdiv((string) $amountMinor, '100', 2);
        $sellerSnapshot = is_array($document['sellerSnapshot'] ?? null) ? $document['sellerSnapshot'] : [];
        $receipt = [
            'client' => $ffd['customer'],
            'company' => [
                'email' => $auth['companyEmail'],
                'inn' => $sellerSnapshot['taxId'] ?? '',
                'payment_address' => $auth['paymentAddress'],
                'sno' => $auth['sno'],
            ],
            'items' => $items,
            'payments' => [['type' => 1, 'sum' => $amountDecimal]],
            'total' => $amountDecimal,
        ];
        if ($correction) {
            $receipt['correction_info'] = $basis['correction_info'] ?? throw new DomainException('Missing correction basis');
        }
        $body = [
            'external_id' => $externalId,
            'timestamp' => $createdAt->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s'),
            ($correction ? 'correction' : 'receipt') => $receipt,
        ];
        if (isset($auth['callbackUrl'])) {
            $body['service'] = ['callback_url' => $auth['callbackUrl']];
        }
        $operation = match ($receiptKind) {
            'sale' => 'sell',
            'refund' => 'sell_refund',
            'correction_sale' => 'sell_correction',
            'correction_refund' => 'sell_refund_correction',
            default => throw new DomainException('Unsupported ATOL receipt kind '.$receiptKind),
        };
        try {
            [$base, $headers] = $this->session($environment, $auth);
            $reply = $this->egress->request('POST', $base.'/'.$operation, ['body' => self::encode($body)], $headers)->throw();

            return self::result(self::decode($reply->body()));
        } catch (ConnectionException|RequestException) {
            return ['state' => 'unknown', 'provider_receipt_id' => null, 'fiscal_document_number' => null];
        }
    }

    /**
     * @param  array<string, mixed>  $auth
     * @return array{state: string, provider_receipt_id: ?string, fiscal_document_number: ?string}
     */
    public function findReceipt(string $environment, string $externalId, ?string $providerReceiptId, array $auth): array
    {
        TransactionGuard::assertTx0();
        if ($providerReceiptId === null || $providerReceiptId === '') {
            return ['state' => 'unknown', 'provider_receipt_id' => null, 'fiscal_document_number' => null];
        }
        try {
            [$base, $headers] = $this->session($environment, $auth);
            $reply = $this->egress->request('GET', $base.'/report/'.rawurlencode($providerReceiptId), [], $headers)->throw();
            $data = self::decode($reply->body());
            if (($data['external_id'] ?? null) !== $externalId || ($data['uuid'] ?? null) !== $providerReceiptId) {
                return ['state' => 'unknown', 'provider_receipt_id' => null, 'fiscal_document_number' => null];
            }

            return self::result($data);
        } catch (ConnectionException|RequestException) {
            return ['state' => 'unknown', 'provider_receipt_id' => null, 'fiscal_document_number' => null];
        }
    }

    public function authenticated(string $raw, string $signature): bool
    {
        return strlen($this->callbackKey) >= 32 && hash_equals(hash_hmac('sha256', $raw, $this->callbackKey), $signature);
    }

    /** @return array<string, mixed> */
    public static function decode(string $raw): array
    {
        $numbers = <<<'REGEX'
~"(?:\\.|[^"\\])*"(*SKIP)(*F)|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+(?:[eE][+-]?[0-9]+)?|[eE][+-]?[0-9]+)~
REGEX;
        $decimalJson = preg_replace($numbers, '"$0"', $raw);
        $data = $decimalJson === null ? null : json_decode($decimalJson, true, flags: JSON_BIGINT_AS_STRING);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $auth @return array{string, array<string, string>} */
    private function session(string $environment, array $auth): array
    {
        $base = $environment === 'test' ? 'https://testonline.atol.ru/possystem/v5' : 'https://online.atol.ru/possystem/v5';
        $token = $this->egress->request('POST', $base.'/getToken', ['json' => ['login' => $auth['atolLogin'], 'pass' => $auth['atolPassword']]])->throw()->json('token');
        if (! is_string($token) || $token === '') {
            throw new DomainException('ATOL authorization unavailable');
        }

        return [$base.'/'.rawurlencode((string) $auth['atolGroup']), ['Token' => $token, 'Content-Type' => 'application/json']];
    }

    /** @param array<string, mixed> $data @return array{state: string, provider_receipt_id: ?string, fiscal_document_number: ?string} */
    private static function result(array $data): array
    {
        $id = $data['uuid'] ?? null;
        $number = $data['payload']['fiscal_document_number'] ?? null;
        $state = match (true) {
            ! is_string($id) || $id === '' => 'unknown',
            ($data['status'] ?? null) === 'done' && (is_string($number) || is_int($number)) => 'registered',
            ($data['status'] ?? null) === 'wait' => 'submitted',
            ($data['status'] ?? null) === 'fail' => 'intervention',
            default => 'unknown',
        };

        return [
            'state' => $state,
            'provider_receipt_id' => is_string($id) && $id !== '' ? $id : null,
            'fiscal_document_number' => $number === null ? null : (string) $number,
        ];
    }

    private static function encode(mixed $value, ?string $field = null): string
    {
        if (in_array($field, ['price', 'sum', 'total', 'quantity'], true)) {
            if (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $value)) {
                throw new DomainException('Invalid ATOL decimal');
            }

            return $value;
        }
        if (! is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $list = array_is_list($value);
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = ($list ? '' : json_encode($key, JSON_THROW_ON_ERROR).':').self::encode($item, (string) $key);
        }

        return $list ? '['.implode(',', $parts).']' : '{'.implode(',', $parts).'}';
    }
}
