<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Documents;

use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\RenderedArtifact;
use Billium\Documents\Enums\DocumentType;
use chillerlan\QRCode\QRCode;
use DateTimeImmutable;
use DateTimeZone;

final readonly class EdufyDocumentRenderer implements DocumentRenderer
{
    public const string NAME = 'edufy.primary-documents';

    public const string VERSION = '1';

    // Pin the Moscow offset used by this renderer version independently of the host's tzdata.
    private const string DOCUMENT_TIME_OFFSET = '+03:00';

    public function __construct(private DocumentRenderBindingStore $bindings) {}

    public function rendererName(): string
    {
        return self::NAME;
    }

    public function rendererVersion(): string
    {
        return self::VERSION;
    }

    public function render(RenderDocumentInput $input): RenderedArtifact
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        $issue = $this->bindings->issue($input);
        $issuedAt = new DateTimeImmutable($issue->issued_at, new DateTimeZone('UTC'));
        $title = match ($input->documentType) {
            DocumentType::Invoice => 'Счёт на оплату',
            DocumentType::Act => 'Акт оказанных услуг',
            DocumentType::UniversalTransfer => 'Универсальный передаточный документ',
            DocumentType::CreditNote => 'Кредит-нота',
            DocumentType::Correction => 'Корректировочный документ',
        };
        $pdf = new DeterministicPdf;
        $heading = $title.' № '.$input->legalNumber;
        $pdf->paragraph($heading, 17);
        $pdf->paragraph($issuedAt->setTimezone(new DateTimeZone(self::DOCUMENT_TIME_OFFSET))->format('d.m.Y'));
        $pdf->space();
        $pdf->row([[261, 'Продавец'], [262, 'Покупатель']]);
        $pdf->row([
            [261, self::party($input->sellerSnapshot)],
            [262, self::party($input->buyerSnapshot)],
        ]);
        $pdf->space();
        $linkedInvoice = $issue->linked_invoice_ref ?? $issue->original_legal_document_ref;
        if ($linkedInvoice) {
            $pdf->paragraph('Связанный счёт '.$linkedInvoice);
        }
        foreach (['kbk' => 'КБК', 'ikz' => 'ИКЗ', 'contractNumber' => 'Договор'] as $key => $caption) {
            if (is_string($input->termsSnapshot[$key] ?? null)) {
                $pdf->paragraph($caption.' '.$input->termsSnapshot[$key]);
            }
        }
        $this->renderAmounts($pdf, $input);
        foreach (($input->displayMetadata['windowManifest'] ?? []) as $item) {
            if (is_array($item)) {
                $pdf->paragraph(($item['description'] ?? $item['componentRef'] ?? '').' '.($item['quantity'] ?? ''));
            }
        }
        if ($input->documentType === DocumentType::Invoice && ($qr = $this->paymentQr($input)) !== null) {
            $pdf->space();
            $pdf->qr($qr);
        }
        $documentId = substr(hash('sha256', $input->legalDocumentRef), 0, 32);
        $bytes = $pdf->bytes($heading, $issuedAt, $documentId);
        $digest = 'sha256:'.hash('sha256', $bytes);
        $this->bindings->freeze($input, $issuedAt, $digest);

        return new RenderedArtifact('application/pdf', $bytes, $digest);
    }

    /** @param array<string, mixed> $party */
    private static function party(array $party): string
    {
        $fields = [
            'legalName' => 'Наименование', 'taxId' => 'ИНН', 'kpp' => 'КПП', 'legalAddress' => 'Адрес',
            'bankName' => 'Банк', 'bik' => 'БИК', 'accountNumber' => 'Расчётный счёт', 'corrAccount' => 'Корреспондентский счёт',
            'treasuryAccount' => 'Казначейский счёт', 'eksAccountNumber' => 'ЕКС', 'treasuryPersonalAccount' => 'Л/С',
            'kbk' => 'КБК', 'oktmo' => 'ОКТМО', 'ikz' => 'ИКЗ', 'contractNumber' => 'Контракт', 'contractDate' => 'Дата контракта',
        ];
        $aliases = ['accountNumber' => 'bankAccount', 'eksAccountNumber' => 'eks'];
        $lines = [];
        foreach ($fields as $key => $caption) {
            $value = $party[$key] ?? $party[$aliases[$key] ?? $key] ?? null;
            if (is_string($value) && $value !== '') {
                $lines[] = $caption.' '.$value;
            }
        }

        return implode("\n", $lines);
    }

    private function renderAmounts(DeterministicPdf $pdf, RenderDocumentInput $input): void
    {
        $taxLines = array_column($input->taxSnapshot['lines'] ?? [], null, 'lineRef');
        $pdf->row([[220, 'Товар или услуга'], [80, 'Количество'], [83, 'Код НДС'], [140, 'Сумма, '.$input->currency]]);
        foreach ($input->linesSnapshot as $line) {
            $tax = $taxLines[$line['lineRef'] ?? ''] ?? [];
            $pdf->row([
                [220, (string) (($line['description'] ?? '') ?: ($line['componentRef'] ?? ''))],
                [80, (string) ($line['quantity'] ?? '')],
                [83, (string) ($tax['taxCode'] ?? $line['taxCode'] ?? '')],
                [140, self::money((int) ($tax['grossMinor'] ?? $line['netMinor'] ?? 0))],
            ]);
        }
        $pdf->space();
        $pdf->paragraph('Без налога '.self::money($input->subtotalMinor).' '.$input->currency);
        $pdf->paragraph('НДС '.self::money($input->taxMinor).' '.$input->currency);
        $pdf->paragraph('Итого '.self::money($input->totalMinor).' '.$input->currency, 12);
        if (isset($input->taxSnapshot['noTaxReason'])) {
            $pdf->paragraph((string) $input->taxSnapshot['noTaxReason']);
        }
        if (isset($input->taxSnapshot['taxPolicyVersion'])) {
            $pdf->paragraph('Налоговая политика '.$input->taxSnapshot['taxPolicyVersion']);
        }
    }

    private static function money(int $minor): string
    {
        return ($minor < 0 ? '-' : '').sprintf('%d,%02d', abs(intdiv($minor, 100)), abs($minor % 100));
    }

    /** @return list<list<bool>>|null */
    private function paymentQr(RenderDocumentInput $input): ?array
    {
        $seller = $input->sellerSnapshot;
        $fields = [
            'Name' => $seller['legalName'] ?? null,
            'PersonalAcc' => $seller['treasuryAccount'] ?? $seller['accountNumber'] ?? $seller['bankAccount'] ?? null,
            'BankName' => $seller['bankName'] ?? null,
            'BIC' => $seller['bik'] ?? null,
            'CorrespAcc' => $seller['eksAccountNumber'] ?? $seller['eks'] ?? $seller['corrAccount'] ?? null,
            'PayeeINN' => $seller['taxId'] ?? null,
            'KPP' => $seller['kpp'] ?? null,
            'Sum' => (string) $input->totalMinor,
            'Purpose' => 'Оплата по счёту '.$input->legalNumber,
            'CBC' => $seller['kbk'] ?? $input->termsSnapshot['kbk'] ?? null,
            'OKTMO' => $seller['oktmo'] ?? null,
            'PersAcc' => $seller['treasuryPersonalAccount'] ?? null,
        ];
        foreach (['Name', 'PersonalAcc', 'BankName', 'BIC', 'CorrespAcc'] as $required) {
            if (trim((string) $fields[$required]) === '') {
                return null;
            }
        }
        $data = ['ST00012'];
        foreach ($fields as $key => $value) {
            if ($value !== null && trim((string) $value) !== '') {
                $data[] = $key.'='.str_replace(['|', "\r", "\n"], ' ', (string) $value);
            }
        }

        return (new QRCode)->addByteSegment(implode('|', $data))->getQRMatrix()->getMatrix(true);
    }
}
