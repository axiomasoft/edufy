<?php

declare(strict_types=1);

namespace Notifications\Application\Routing;

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;

final readonly class ResolveBillingAlertRecipients
{
    public function __construct(private Repository $config) {}

    /** @return list<string> */
    public function resolve(EventEnvelopeData $event, string $tenantKey): array
    {
        $directory = $this->config->get('notifications.billing_alert_recipients', [])[$tenantKey] ?? [];
        $payload = $event->payload;

        if (in_array($event->name, ['billing.balance.low', 'billing.burn.threshold'], true)) {
            $account = $payload['account_ref'] ?? $payload['account_id'] ?? null;
            $ids = is_string($account) ? $directory['credit'][strtolower($account)] ?? [] : [];
        } else {
            [$seller, $account] = $event->name === 'billing.invoice.issued'
                ? [$payload['sellerRef'] ?? null, $payload['payload']['billing_account_ref'] ?? null]
                : [$payload['seller_ref'] ?? null, $payload['billing_account_ref'] ?? null];
            $ids = is_string($seller) && is_string($account) ? $directory['billium'][$seller][$account] ?? [] : [];
            // Commerce's personal billing profiles use acct:{owner_type}:{owner_id}.
            if ($ids === [] && is_string($account) && preg_match('/\Aacct:(?:parent|student|tutor):(.+)\z/', $account, $match)) {
                $ids = [$match[1]];
            }
        }

        return $this->uuidList($ids) ?: $this->uuidList($payload['recipient_ids'] ?? []);
    }

    /** @return list<string> */
    private function uuidList(mixed $ids): array
    {
        if (! is_array($ids) || ! array_is_list($ids)) {
            return [];
        }

        return array_values(array_unique(array_map(strtolower(...), array_filter($ids, Str::isUuid(...)))));
    }
}
