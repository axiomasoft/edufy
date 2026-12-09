<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Messenger\Application\Ports\Platform\LifecycleSchoolDirectory;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class MessengerErasureHandler implements ErasureHandler
{
    public function __construct(
        private MessengerPort|false|null $port = null,
        private TenantContext|false|null $tenant = null,
        private LifecycleSchoolDirectory|false|null $schools = null,
    ) {}

    public function erase(
        string $subjectUserId,
        ?float $deadline = null,
        ?string $requestId = null,
        string $scopeKind = 'all_spaces',
    ): ErasureReport {
        OwnerAdmission::require('community.infrastructure.erasure.messengererasurehandler.erase');
        $counts = ['host_rows_anonymized' => 0, 'port_not_implemented' => 0, 'port_failed' => 0];

        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($subjectUserId, &$counts): void {
            $counts['host_rows_anonymized'] += HeldMessage::query()
                ->where('sender_id', $subjectUserId)
                ->update(['body' => null, 'attachments' => null]);
            $counts['host_rows_anonymized'] += BridgeEvent::query()
                ->where('subject_public_id', $subjectUserId)
                ->update(['chatom_message_ref' => null]);
        });

        foreach (OwnerAdmission::resolve($this->schools, LifecycleSchoolDirectory::class)->schoolIds() as $schoolId) {
            OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($subjectUserId, &$counts): void {
                $counts['host_rows_anonymized'] += ErasureSchoolQuery::scoped(ChannelMeta::class)
                    ->where('provisioned_by', $subjectUserId)
                    ->update(['provisioned_by' => null]);
                $counts['host_rows_anonymized'] += ErasureSchoolQuery::scoped(ModerationRecord::class)
                    ->where('hidden_by', $subjectUserId)
                    ->update(['hidden_by' => null, 'hidden_at' => null]);
            });
        }

        $portResult = OwnerAdmission::resolve($this->port, MessengerPort::class)->erase(
            subjectUserId: $subjectUserId,
            requestId: $requestId,
            scopeKind: $scopeKind,
        );
        if (! $portResult->implemented) {
            $counts['port_not_implemented'] = 1;
        } elseif (! $portResult->success) {
            $counts['port_failed'] = 1;
        } else {
            $counts['port_erased'] = array_sum($portResult->counts);
        }

        return new ErasureReport(
            action: $counts['port_not_implemented'] > 0 ? 'retain' : 'anonymize',
            counts: $counts,
            retentionBasis: $counts['port_not_implemented'] > 0
                ? 'DP-08 §4.11: контент Chatom обходится через MessengerPort::erase; драйвер не реализован.'
                : null,
        );
    }
}
