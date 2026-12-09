<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Domain\Enums\RussianAccountKind;
use Billing\Domain\Exceptions\InvalidRequisitesException;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Table(name: 'bil_billing_profiles')]
final class BillingProfile extends Model
{
    use HasUuids;

    public const REQUISITES = [
        'payment_terms_days', 'account_kind', 'bank_name', 'bik', 'account_number', 'corr_account_number',
        'eks_account_number', 'treasury_personal_account', 'kbk', 'oktmo', 'ikz', 'contract_number', 'contract_date',
        'edo_operator', 'edo_box_id', 'contact_email', 'contact_phone',
    ];

    private const SNAPSHOT_KEYS = [
        'legal_name' => 'legalName', 'inn' => 'taxId', 'kpp' => 'kpp', 'ogrn' => 'ogrn',
        'account_kind' => 'accountKind', 'bank_name' => 'bankName', 'bik' => 'bik',
        'account_number' => 'accountNumber', 'eks_account_number' => 'eksAccountNumber',
        'corr_account_number' => 'corrAccount', 'treasury_personal_account' => 'treasuryPersonalAccount',
        'kbk' => 'kbk', 'oktmo' => 'oktmo', 'ikz' => 'ikz', 'legal_address' => 'legalAddress',
        'contact_email' => 'email', 'signatory_name' => 'signatoryName', 'signatory_title' => 'signatoryTitle',
        'signatory_basis' => 'signatoryBasis', 'tax_regime' => 'taxRegime', 'edu_license_number' => 'eduLicenseNumber',
        'edu_license_issued_at' => 'eduLicenseIssuedAt', 'contract_number' => 'contractNumber',
        'contract_date' => 'contractDate',
    ];

    protected $fillable = self::REQUISITES;

    protected function casts(): array
    {
        return [
            'account_kind' => RussianAccountKind::class,
            'contract_date' => 'immutable_date',
            'archived_at' => 'immutable_datetime',
            'is_default' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<LegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    /** @return array<string, string> */
    public function toBilliumBuyerSnapshot(): array
    {
        return $this->billiumSnapshot();
    }

    /** @return array<string, string> */
    public function toBilliumSellerSnapshot(): array
    {
        return $this->billiumSnapshot();
    }

    /** @param list<string> $requiredFields Billium DocumentProfile::requiredFields */
    public function assertSatisfiesRequiredFields(array $requiredFields): void
    {
        $snapshot = $this->billiumSnapshot();

        foreach ($requiredFields as $field) {
            $key = preg_replace('/^(?:buyer|seller)\./D', '', $field);
            if (trim($snapshot[$key] ?? '') === '') {
                throw new InvalidRequisitesException($field);
            }
        }
    }

    /** @return array<string, mixed> */
    public function requisites(): array
    {
        $fields = array_merge(
            array_fill_keys([...LegalEntity::REQUISITES, ...self::REQUISITES], null),
            array_intersect_key($this->legalEntity->getAttributes(), array_flip(LegalEntity::REQUISITES)),
            array_intersect_key($this->getAttributes(), array_flip(self::REQUISITES)),
        );
        $fields['payment_terms_days'] = (int) $fields['payment_terms_days'];
        $fields['contract_date'] = $this->contract_date?->toDateString();
        $fields['edu_license_issued_at'] = $this->legalEntity->edu_license_issued_at?->toDateString();

        return $fields;
    }

    /** @return array<string, string> */
    private function billiumSnapshot(): array
    {
        $fields = $this->requisites();
        $snapshot = [];
        foreach (self::SNAPSHOT_KEYS as $field => $key) {
            if (is_string($fields[$field]) && trim($fields[$field]) !== '') {
                $snapshot[$key] = $fields[$field];
                $snapshot[$field] = $fields[$field];
            }
        }

        return $snapshot;
    }
}
