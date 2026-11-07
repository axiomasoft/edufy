<?php

declare(strict_types=1);

namespace Notifications\Application\Delivery;

use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Contracts\RecipientDisclosureAuthorityPort;
use Notifications\Domain\Models\NotificationExternalIntent;
use Notifications\Domain\Models\NotificationPreference;

/**
 * Qualifies Notification lifecycle erasure across preferences, durable NotificationExternalIntents,
 * and external provider custody (I23 LD8, S17).
 */
final readonly class QualifiedNotificationCascadeErasure
{
    public function __construct(
        private ExternalDeliveryProvider $provider,
        private RecipientDisclosureAuthorityPort $authority,
    ) {}

    /**
     * @return array{
     *     preferences_deleted: int,
     *     external_pending_cancelled: int,
     *     external_reconciled_without_resend: int,
     *     external_provider_deleted: int,
     *     external_retained_lawful: int,
     *     external_unverified_remote_erasure: int,
     *     overall_disposition: 'deleted'|'retained_lawful'|'unverified_remote_erasure'
     * }
     */
    public function eraseSubjectCascade(string $subjectUserId): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Notification cascade erasure must run outside an open SQL transaction.');
        }

        /** @var int $preferencesDeleted */
        $preferencesDeleted = NotificationPreference::query()->where('user_id', $subjectUserId)->delete();

        $pendingCancelled = 0;
        $reconciledWithoutResend = 0;
        $providerDeleted = 0;
        $retainedLawful = 0;
        $unverifiedRemote = 0;

        $externalRows = NotificationExternalIntent::query()->orderBy('id')->get();
        foreach ($externalRows as $row) {
            if (! in_array($subjectUserId, $row->recipient_ids, true)) {
                continue;
            }

            if ($row->state === 'pending') {
                $row->state = 'failed';
                $row->reason = 'erasure';
                $row->recipient_ids = [];
                $row->recipient_results = [];
                $row->save();
                $pendingCancelled++;

                continue;
            }

            if (in_array($row->state, ['submitting', 'uncertain'], true)) {
                // Reconcile unknown in-flight provider state via status() without re-sending!
                $providerKey = $row->provider_key;
                $status = $providerKey !== null ? $this->provider->status($providerKey) : 'absent';
                $reconciledWithoutResend++;

                if ($status === 'accepted' && $providerKey !== null) {
                    $row->state = 'confirmed';
                } else {
                    $row->state = 'failed';
                    $row->reason = 'erasure';
                    $row->recipient_ids = [];
                    $row->recipient_results = [];
                    $row->save();

                    continue;
                }
            }

            if ($row->state === 'confirmed' && $row->provider_key !== null) {
                $remoteErase = $this->authority->eraseExternalProviderReceipt($row->provider_key, $subjectUserId);
                $remoteStatus = $remoteErase['status'] ?? 'unverified_remote_erasure';
                if ($remoteStatus === 'deleted') {
                    $providerDeleted++;
                    $row->recipient_ids = [];
                    $row->recipient_results = [];
                    $row->save();
                } elseif ($remoteStatus === 'retained_lawful') {
                    $retainedLawful++;
                } else {
                    $unverifiedRemote++;
                }
            }
        }

        $overallDisposition = match (true) {
            $unverifiedRemote > 0 => 'unverified_remote_erasure',
            $retainedLawful > 0 => 'retained_lawful',
            default => 'deleted',
        };

        return [
            'preferences_deleted' => $preferencesDeleted,
            'external_pending_cancelled' => $pendingCancelled,
            'external_reconciled_without_resend' => $reconciledWithoutResend,
            'external_provider_deleted' => $providerDeleted,
            'external_retained_lawful' => $retainedLawful,
            'external_unverified_remote_erasure' => $unverifiedRemote,
            'overall_disposition' => $overallDisposition,
        ];
    }
}
