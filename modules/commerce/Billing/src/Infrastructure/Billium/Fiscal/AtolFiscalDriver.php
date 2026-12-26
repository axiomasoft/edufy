<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Fiscal;

use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Data\Fiscal\FiscalCallbackEnvelope;
use Billium\Execution\Data\Fiscal\FiscalCallbackVerification;
use Billium\Execution\Data\Fiscal\FiscalDriverCapabilities;
use Billium\Execution\Data\Fiscal\FiscalDriverResult;
use Billium\Execution\Data\Fiscal\FiscalIntentRecord;
use Billium\Execution\Data\Fiscal\FiscalLookupRequest;
use Billium\Execution\Data\Fiscal\FiscalRegisterRequest;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use DateTimeZone;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final readonly class AtolFiscalDriver implements FiscalDriver
{
    public function __construct(private EdufyDispatchEgress $egress, private EdufyMerchantCredentials $credentials,
        private EdufyFiscalPolicySelector $policy, private ExecutionStore $store, #[\SensitiveParameter] private string $callbackKey = '') {}

    public function driverId(): string
    {
        return 'atol';
    }

    public function contractVersion(): string
    {
        return 'atol.v5';
    }

    public function capabilities(): FiscalDriverCapabilities
    {
        return new FiscalDriverCapabilities('atol', $this->contractVersion(), [FiscalRoute::FiscalDriver], [FiscalCallbackTrustStrategy::HmacSignature]);
    }

    public function registerReceipt(FiscalRegisterRequest $request): FiscalDriverResult
    {
        EdufyDispatchEgress::assertTx0();
        $intent = $request->intent;
        $kind = $intent->receiptKind;
        $correction = in_array($kind, [FiscalReceiptKind::CorrectionSale, FiscalReceiptKind::CorrectionRefund], true);
        $purpose = in_array($kind, [FiscalReceiptKind::Refund, FiscalReceiptKind::CorrectionRefund], true) ? 'refund' : 'new';
        $auth = $this->credentials->material($request->credentials, $intent->merchantAccountRef, $purpose);
        $op = $this->store->operation($intent->scope, $intent->operationRef) ?? throw new DomainException('Missing fiscal operation');
        $plan = $this->credentials->claims('payment', [$op->binding, $op->operationRef]);
        $basis = $request->payloadSnapshot['receiptPayload'] ?? [];
        $document = $this->policy->document($intent->scope, $correction ? $basis['legalDocumentRef'] : $plan['legalDocumentRef'], $request->amount);
        $ffd = $this->policy->receipt($document);
        $items = [];
        foreach ($ffd['items'] as $line) {
            $price = $line['amount']['value'];
            $items[] = ['name' => $line['description'], 'price' => $price, 'sum' => bcround(bcmul($price, $line['quantity'], 12), 2),
                'quantity' => $line['quantity'], 'measure' => 0, 'payment_method' => $line['payment_mode'],
                'payment_object' => $line['payment_subject'] === 'commodity' ? 1 : 4,
                'vat' => ['type' => match ($line['vat_code']) {
                    1 => 'none', 2 => 'vat0', 3 => 'vat10', 4 => 'vat20', 7 => 'vat5', 8 => 'vat7', 11 => 'vat22'
                }]];
        }
        $receipt = ['client' => $ffd['customer'], 'company' => ['email' => $auth['companyEmail'], 'inn' => $document->sellerSnapshot['taxId'],
            'payment_address' => $auth['paymentAddress'], 'sno' => $auth['sno']], 'items' => $items,
            'payments' => [['type' => 1, 'sum' => $request->amount->amount()]], 'total' => $request->amount->amount()];
        if ($correction) {
            $receipt['correction_info'] = $basis['correction_info'] ?? throw new DomainException('Missing correction basis');
        }
        $body = ['external_id' => $request->externalId, 'timestamp' => $intent->createdAt->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s'),
            ($correction ? 'correction' : 'receipt') => $receipt];
        if (isset($auth['callbackUrl'])) {
            $body['service'] = ['callback_url' => $auth['callbackUrl']];
        }
        $operation = match ($kind) {
            FiscalReceiptKind::Sale => 'sell', FiscalReceiptKind::Refund => 'sell_refund',
            FiscalReceiptKind::CorrectionSale => 'sell_correction', FiscalReceiptKind::CorrectionRefund => 'sell_refund_correction',
        };
        try {
            [$base, $headers] = $this->session($intent, $auth);
            $reply = $this->egress->request('POST', $base.'/'.$operation, ['body' => self::encode($body)], $headers)->throw();

            return $this->result(self::decode($reply->body()));
        } catch (ConnectionException|RequestException) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
        }
    }

    public function findReceipt(FiscalLookupRequest $request): FiscalDriverResult
    {
        EdufyDispatchEgress::assertTx0();
        if ($request->providerReceiptId === null) {
            // ATOL report requires its assigned UUID. A lost submit is recoverable via the signed callback.
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
        }
        try {
            $auth = $this->credentials->material($request->credentials, $request->intent->merchantAccountRef, 'lookup');
            [$base, $headers] = $this->session($request->intent, $auth);
            $reply = $this->egress->request('GET', $base.'/report/'.rawurlencode($request->providerReceiptId), [], $headers)->throw();
            $data = self::decode($reply->body());
            if (($data['external_id'] ?? null) !== $request->externalId || ($data['uuid'] ?? null) !== $request->providerReceiptId) {
                return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
            }

            return $this->result($data);
        } catch (ConnectionException|RequestException) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
        }
    }

    private function session(FiscalIntentRecord $intent, array $auth): array
    {
        $base = $intent->scope->environment === 'test' ? 'https://testonline.atol.ru/possystem/v5' : 'https://online.atol.ru/possystem/v5';
        $token = $this->egress->request('POST', $base.'/getToken', ['json' => ['login' => $auth['atolLogin'], 'pass' => $auth['atolPassword']]])->throw()->json('token');
        if (! is_string($token) || $token === '') {
            throw new DomainException('ATOL authorization unavailable');
        }

        return [$base.'/'.rawurlencode($auth['atolGroup']), ['Token' => $token, 'Content-Type' => 'application/json']];
    }

    /** ATOL returns decimal money as JSON numbers. Preserve the original decimal tokens on intake. */
    public static function decode(string $raw): array
    {
        $numbers = <<<'REGEX'
~"(?:\\.|[^"\\])*"(*SKIP)(*F)|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+(?:[eE][+-]?[0-9]+)?|[eE][+-]?[0-9]+)~
REGEX;
        $decimalJson = preg_replace($numbers, '"$0"', $raw);
        $data = $decimalJson === null ? null : json_decode($decimalJson, true, flags: JSON_BIGINT_AS_STRING);

        return is_array($data) ? $data : [];
    }

    /** Emit the numeric tokens required by ATOL directly from exact decimal strings. */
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

    public function verifyCallback(FiscalCallbackEnvelope $envelope, FiscalIntentRecord $intent): FiscalCallbackVerification
    {
        $raw = $envelope->payload['raw'] ?? null;
        if (! is_string($raw) || ! $this->authenticated($raw, $envelope->signature) || $envelope->scope != $intent->scope
            || $envelope->driverId !== 'atol' || $envelope->driverContractVersion !== $this->contractVersion()
            || $envelope->trustStrategy !== FiscalCallbackTrustStrategy::HmacSignature || $envelope->externalId !== $intent->externalId) {
            return new FiscalCallbackVerification(false, rejectionReason: 'callback_authentication_failed');
        }
        $data = self::decode($raw);
        if (($data['external_id'] ?? null) !== $intent->externalId || ($intent->providerReceiptId !== null && ($data['uuid'] ?? null) !== $intent->providerReceiptId)
            || $envelope->externalEventId !== hash('sha256', $raw)) {
            return new FiscalCallbackVerification(false, rejectionReason: 'receipt_identity_mismatch');
        }

        return new FiscalCallbackVerification(true, $this->result($data));
    }

    public function authenticated(string $raw, string $signature): bool
    {
        return strlen($this->callbackKey) >= 32 && hash_equals(hash_hmac('sha256', $raw, $this->callbackKey), $signature);
    }

    private function result(array $data): FiscalDriverResult
    {
        $id = $data['uuid'] ?? null;
        $number = $data['payload']['fiscal_document_number'] ?? null;
        $state = match (true) {
            ! is_string($id) || $id === '' => FiscalDriverOutcomeState::Unknown,
            ($data['status'] ?? null) === 'done' && (is_string($number) || is_int($number)) => FiscalDriverOutcomeState::Registered,
            ($data['status'] ?? null) === 'wait' => FiscalDriverOutcomeState::Submitted,
            ($data['status'] ?? null) === 'fail' => FiscalDriverOutcomeState::Intervention,
            default => FiscalDriverOutcomeState::Unknown,
        };

        return new FiscalDriverResult($state, $id, $number === null ? null : (string) $number);
    }
}
