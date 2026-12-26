<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Billing-local renewal consent check replacing legacy Billium\Collection\CollectionConsentGuard. */
final readonly class RenewalConsentGuard
{
    public function isActive(string $customerRef, string $paymentMethodRef): bool
    {
        if (trim($customerRef) === '' || trim($paymentMethodRef) === '') {
            return false;
        }
        $profile = DB::connection((string) config('billium_rust.connection', 'commerce'))
            ->table('commerce.bil_billing_profiles as p')
            ->join('commerce.bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where('p.is_default', true)
            ->whereNull('p.archived_at')
            ->where(static function ($query) use ($customerRef): void {
                $ref = str_starts_with($customerRef, 'customer:') ? substr($customerRef, 9) : $customerRef;
                if (str_starts_with($ref, 'school:')) {
                    $query->where('e.owner_type', 'school')->where('e.owner_id', substr($ref, 7));
                } elseif (preg_match('/\A(?:user|parent|student|tutor):([0-9a-f-]{36})\z/i', $ref, $m) === 1) {
                    $query->whereIn('e.owner_type', ['parent', 'student', 'tutor'])->where('e.owner_id', strtolower($m[1]));
                } else {
                    $query->where('p.billium_account_ref', $customerRef);
                }
            })
            ->first(['p.billium_account_ref']);
        if ($profile === null || $profile->billium_account_ref === null) {
            throw new DomainException('Billing profile unavailable for renewal consent check');
        }
        $grants = config('edufy-billing-host.renewal_consents', []);

        return is_array($grants) && in_array($paymentMethodRef, (array) ($grants[$profile->billium_account_ref] ?? []), true);
    }
}
