<?php

declare(strict_types=1);

namespace Notifications\Application\Crisis;

use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Events\CrisisInboxDelivered;
use Notifications\Domain\Models\Notification;
use Throwable;

/** Read-only owner IO precedes one local atomic inbox/receipt/dedup commit. Safe to retry after a lost SQL ACK. */
final readonly class DeliverCrisisInbox
{
    public function __construct(
        private TenantContext $tenant,
        private CrisisStakeholderReader $parents,
        private ContactDirectory $contacts,
        private CategoryRegistry $categories,
        private EventRegistry $registry,
        private EventBus $events,
    ) {}

    /** @return array{delivered: int, unresolved: int} */
    public function execute(int $limit = 20): array
    {
        ServiceCatalog::requireCapability('notifications.crisis.inbox.deliver', 'notifications');
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Crisis recipient reads require a committed intent outside SQL locks.');
        }
        $delivered = 0;
        $rows = $this->intents()->whereIn('state', ['pending', 'uncertain'])->orderBy('state')->orderBy('created_at')->orderBy('id')
            ->limit(min(max($limit, 1), 100))->get();
        foreach ($rows as $row) {
            try {
                $reference = CrisisInboxReference::fromKey($row->idempotency_key);
                $applied = $this->tenant->runFor(new TenantKey('school', $reference->schoolId), function () use ($reference, $row): bool {
                    $parents = $this->currentParents($reference);

                    return $this->commit($row->id, $row->event_id, $row->idempotency_key, $reference, $parents);
                });
                $delivered += $applied ? 1 : 0;
            } catch (Throwable $error) {
                // A lost commit ACK may already have confirmed the row. Never downgrade that durable fact.
                $this->intents()->where('id', $row->id)->whereIn('state', ['pending', 'uncertain'])->update(['state' => 'uncertain']);
                Log::warning('notifications.crisis.inbox_unresolved', ['event_id' => $row->event_id, 'exception' => $error::class]);
            }
        }

        return ['delivered' => $delivered, 'unresolved' => $this->intents()->where('state', '!=', 'confirmed')->count()];
    }

    /** @return list<string> */
    private function currentParents(CrisisInboxReference $reference): array
    {
        $ids = $this->parents->recipientUserIds(studentId: $reference->studentId, roles: ['legal_representative']);
        if (! array_is_list($ids) || $ids === [] || count($ids) > 100
            || ! array_all($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
            throw new LogicException('Current mandatory parent proof is missing or malformed.');
        }
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        sort($ids);
        $resolved = $this->contacts->resolve(accountIds: $ids, purpose: 'crisis.inbox');
        $contacts = array_column($resolved['contacts'], null, 'account_id');
        if ($resolved['refusals'] !== [] || count($contacts) !== count($resolved['contacts']) || count($contacts) !== count($ids)) {
            throw new LogicException('Current mandatory parent inbox is unavailable.');
        }
        foreach ($ids as $id) {
            $contact = $contacts[$id] ?? [];
            if (($contact['canonical_account_id'] ?? null) !== $id || ($contact['disposition'] ?? null) !== 'active'
                || ($contact['channel'] ?? null) !== 'in_app') {
                throw new LogicException('Current mandatory parent inbox is unavailable.');
            }
        }

        return $ids;
    }

    /** @param list<string> $parents */
    private function commit(string $intentId, string $sourceEventId, string $key, CrisisInboxReference $reference, array $parents): bool
    {
        return DB::transaction(function () use ($intentId, $sourceEventId, $key, $reference, $parents): bool {
            $locked = $this->intents()->where('id', $intentId)->whereIn('state', ['pending', 'uncertain'])->lockForUpdate()->first();
            if ($locked === null) {
                return false;
            }
            if ($locked->event_id !== $sourceEventId || $locked->idempotency_key !== $key) {
                throw new LogicException('Crisis inbox reference changed after recipient resolution.');
            }
            $this->categories->assertEmitter(category: NotificationCategory::Crisis, moduleShort: 'aicore');
            $category = $this->categories->definition(category: NotificationCategory::Crisis);
            if (! $category->isCrisisFloor || ! in_array(NotificationChannel::InApp, $category->allowedChannels, true)) {
                throw new LogicException('Mandatory native crisis floor is unavailable.');
            }
            foreach ($parents as $parent) {
                Notification::query()->create([
                    'type' => 'crisis', 'notifiable_type' => 'Identity\\Domain\\Models\\User', 'notifiable_id' => $parent,
                    'category' => NotificationCategory::Crisis, 'school_id' => $reference->schoolId, 'delivered_in_digest' => false,
                    'data' => ['event_id' => $sourceEventId, 'event_name' => 'aicore.crisis.detected',
                        'crisis_event_id' => $reference->crisisId, 'student_id' => $reference->studentId],
                ]);
            }
            $this->events->publish(new CrisisInboxDelivered(tenant: $this->tenant, registry: $this->registry, payload: [
                'source_event_id' => $sourceEventId, 'crisis_event_id' => $reference->crisisId, 'student_id' => $reference->studentId,
                'parent_recipient_ids' => $parents, 'channel' => 'inapp', 'inbox_recorded_at' => now()->format('Y-m-d\TH:i:s.uP'),
            ]));
            $this->intents()->where('id', $intentId)->update(['state' => 'confirmed']);

            return true;
        });
    }

    private function intents(): Builder
    {
        return DB::table('carrier_intents')->where('consumer_key', RecordCrisisInbox::CONSUMER)->where('kind', RecordCrisisInbox::KIND);
    }
}
