<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Domain\Tax\TaxComputationInput;
use DomainException;

/** Neutral fiscal route selector and FFD 1.2 receipt builder for Rust Billium documents. */
final readonly class FiscalPolicyResolver
{
    public function select(string $segment, string $method, string $cashRegister = 'yookassa'): string
    {
        if (in_array($segment, ['b2g', 'b2b'], true) && $method === 'bank_transfer') {
            return 'none';
        }
        if ($segment !== 'b2c' || ! in_array($method, ['bank_card', 'card', 'sbp'], true)) {
            throw new DomainException('Unknown fiscal policy for payment');
        }

        return match ($cashRegister) {
            'yookassa' => 'psp_passthrough',
            'atol' => 'fiscal_driver',
            default => throw new DomainException('Unknown cash register'),
        };
    }

    /**
     * Build FFD lines from a frozen legal document snapshot (issued invoice or credit note).
     *
     * @param  array<string, mixed>  $document
     * @return array{customer: array{email: string}, items: list<array<string, mixed>>}
     */
    public function receipt(array $document): array
    {
        $taxSnapshot = is_array($document['taxSnapshot'] ?? null) ? $document['taxSnapshot'] : [];
        $linesSnapshot = is_array($document['linesSnapshot'] ?? null) ? $document['linesSnapshot'] : [];
        $buyerSnapshot = is_array($document['buyerSnapshot'] ?? null) ? $document['buyerSnapshot'] : [];
        $totalMinor = (string) ($document['totalMinor'] ?? '0');

        $tax = array_column((array) ($taxSnapshot['lines'] ?? []), null, 'lineRef');
        $items = [];
        $total = '0';
        foreach ($linesSnapshot as $line) {
            $snapshot = $tax[$line['lineRef']] ?? throw new DomainException('Missing frozen tax line');
            $gross = (string) $snapshot['grossMinor'];
            $quantity = (string) $line['quantity'];
            if (! ctype_digit($gross) || ! preg_match('/\A\d+(?:\.\d+)?\z/', $quantity) || bccomp($quantity, '0', 12) <= 0) {
                throw new DomainException('Invalid receipt line amount or quantity');
            }
            $value = bcround(bcdiv(bcdiv($gross, '100', 2), $quantity, 12), 2);
            if (bccomp(bcround(bcmul($value, $quantity, 12), 2), bcdiv($gross, '100', 2), 2) !== 0) {
                throw new DomainException('Line price cannot represent the frozen gross amount exactly');
            }
            $total = bcadd($total, $gross, 0);
            $code = match ($snapshot['taxCode']) {
                'RU_VAT_0' => 2, 'RU_VAT_10' => 3, 'RU_VAT_22' => 11, 'RU_VAT_20' => 4, 'RU_USN_VAT_5' => 7, 'RU_USN_VAT_7' => 8,
                'RU_EXEMPT_EDU_ART_149_2_14', 'RU_EXEMPT_USN_ART_145', 'RU_EXEMPT_USN_ART_145_EXEMPT', 'RU_EXEMPT_INDIVIDUAL', 'RU_EXEMPT_NPD_422_FZ' => 1,
                default => throw new DomainException('Unsupported frozen VAT code'),
            };
            $items[] = [
                'description' => mb_substr(($line['description'] ?? '') ?: $line['componentRef'], 0, 128),
                'quantity' => $quantity,
                'amount' => ['value' => $value, 'currency' => 'RUB'],
                'vat_code' => $code,
                'measure' => 'piece',
                'payment_mode' => 'full_payment',
                'payment_subject' => $line['paymentSubject'] ?? (in_array(TaxComputationInput::categoryForComponent($line['componentRef']), ['physical_goods', 'reduced_vat_goods', 'zero_rated_export'], true) ? 'commodity' : 'service'),
            ];
        }
        $email = $buyerSnapshot['email'] ?? null;
        if ($items === [] || $totalMinor !== $total || ! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Incomplete fiscal receipt');
        }

        return ['customer' => ['email' => $email], 'items' => $items];
    }
}
