<?php

declare(strict_types=1);

namespace Notifications\Application\Crisis;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Application\Ports\Identity\ManualCrisisStaffAudience;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Ramsey\Uuid\Uuid;
use Throwable;

/** Current staff/contact facts precede a local inbox/dedup/intent transaction; optional AI is not involved. */
final readonly class DeliverManualCrisisInbox
{
    public function __construct(private TenantContext $tenant, private ManualCrisisStaffAudience $staff,
        private ContactDirectory $contacts, private CategoryRegistry $categories) {}

    /** @return array{delivered: int, unresolved: int} */
    public function execute(int $limit = 20): array
    {
        ServiceCatalog::requireCapability('notifications.moderation_crisis.inbox.deliver', 'notifications');
        DB::transactionLevel() === 0 || throw new LogicException('Manual crisis delivery requires owner reads outside SQL locks.');
        $rows = $this->intents()->whereIn('state', ['pending', 'uncertain'])->orderBy('created_at')->orderBy('id')
            ->limit(min(max($limit, 1), 100))->get();
        $delivered = 0;
        foreach ($rows as $row) {
            try {
                $parts = explode(':', $row->idempotency_key);
                if (count($parts) !== 2 || ! Str::isUuid($parts[0]) || ! Str::isUuid($parts[1])) {
                    throw new LogicException('Invalid manual crisis scope/reference.');
                }
                [$school, $report] = $parts;
                $done = $this->tenant->runFor(new TenantKey('school', $school), function () use ($row, $school, $report): bool {
                    $recipients = $this->currentRecipients($school);

                    return $this->commit($row->id, $row->event_id, $row->idempotency_key, $school, $report, $recipients);
                });
                $delivered += $done ? 1 : 0;
            } catch (Throwable $error) {
                $this->intents()->where('id', $row->id)->whereIn('state', ['pending', 'uncertain'])->update(['state' => 'uncertain']);
                Log::warning('notifications.manual_crisis.inbox_unresolved', ['event_id' => $row->event_id, 'exception' => $error::class]);
            }
        }

        return ['delivered' => $delivered, 'unresolved' => $this->intents()->where('state', '!=', 'confirmed')->count()];
    }

    /** @return list<string> */
    private function currentRecipients(string $school): array
    {
        $ids = $this->staff->currentAdminIds($school);
        if ($ids === [] || ! array_is_list($ids) || count($ids) > 1000
            || ! array_all($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
            throw new LogicException('Required current staff audience is unavailable.');
        }
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        sort($ids);
        foreach (array_chunk($ids, 100) as $batch) {
            $resolved = $this->contacts->resolve($batch, 'crisis.inbox');
            $contacts = array_column($resolved['contacts'], null, 'account_id');
            if ($resolved['refusals'] !== [] || count($contacts) !== count($resolved['contacts']) || count($contacts) !== count($batch)) {
                throw new LogicException('Required canonical staff inbox is unavailable.');
            }
            foreach ($batch as $id) {
                $contact = $contacts[$id] ?? [];
                if (($contact['canonical_account_id'] ?? null) !== $id || ($contact['disposition'] ?? null) !== 'active'
                    || ($contact['channel'] ?? null) !== 'in_app') {
                    throw new LogicException('Required canonical staff inbox is unavailable.');
                }
            }
        }

        return $ids;
    }

    /** @param list<string> $recipients */
    private function commit(string $intentId, string $eventId, string $key, string $school, string $report, array $recipients): bool
    {
        return DB::transaction(function () use ($intentId, $eventId, $key, $school, $report, $recipients): bool {
            $row = $this->intents()->where('id', $intentId)->whereIn('state', ['pending', 'uncertain'])->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            if ($row->event_id !== $eventId || $row->idempotency_key !== $key) {
                throw new LogicException('Manual crisis reference changed after audience observation.');
            }
            $category = new CategoryKey(RecordManualCrisisInbox::CATEGORY);
            $this->categories->assertEmitter($category, 'moderation');
            $definition = $this->categories->definition($category);
            if (! $definition->isCrisisFloor || ! in_array(NotificationChannel::InApp, $definition->allowedChannels, true)) {
                throw new LogicException('Mandatory manual crisis floor is unavailable.');
            }
            foreach ($recipients as $recipient) {
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:moderation-crisis:'.$key.':'.$recipient)->toString();
                $notification = Notification::query()->where('notifications.school_id', $school)->firstOrCreate(['id' => $id], [
                    'type' => 'crisis', 'notifiable_type' => 'Identity\\Domain\\Models\\User', 'notifiable_id' => $recipient,
                    'category' => $category, 'school_id' => $school, 'delivered_in_digest' => false,
                    'data' => ['event_id' => $eventId, 'event_name' => RecordManualCrisisInbox::EVENT, 'report_id' => $report],
                ]);
                if ($notification->school_id !== $school || $notification->notifiable_id !== $recipient
                    || $notification->category->value !== RecordManualCrisisInbox::CATEGORY
                    || ($notification->data['report_id'] ?? null) !== $report
                    || ($notification->data['event_name'] ?? null) !== RecordManualCrisisInbox::EVENT) {
                    throw new LogicException('Manual inbox dedup reference belongs to another effect.');
                }
            }
            $this->intents()->where('id', $intentId)->update(['state' => 'confirmed']);

            return true;
        });
    }

    private function intents(): Builder
    {
        return DB::table('carrier_intents')->where('consumer_key', RecordManualCrisisInbox::CONSUMER)->where('kind', RecordManualCrisisInbox::KIND);
    }
}
