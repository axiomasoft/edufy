<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Application\Ledger\ReadSchoolCreditActivity;
use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditEntryType;
use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** School-scoped selectors and current activity of the Commerce-owned ledger. */
final readonly class SchoolCreditReadHandlers
{
    public function __construct(private ReadSchoolCreditActivity $activity, private TenantContext $tenant) {}

    public function resolve(OperationRequest $request): HandlerResult
    {
        return $this->within($request, function (string $school) use ($request): HandlerResult {
            if ($request->payload['subject']['school_id'] !== $school) {
                throw new WireException(ErrorCode::Forbidden);
            }

            return new HandlerResult(['result' => $this->activity->accountId($school)]);
        });
    }

    public function entriesFor(OperationRequest $request): HandlerResult
    {
        return $this->within($request, function (string $school) use ($request): HandlerResult {
            $p = $request->payload;
            $from = $p['from'] === null ? null : new DateTimeImmutable($p['from']);
            $to = $p['to'] === null ? null : new DateTimeImmutable($p['to']);
            if ($from !== null && $to !== null && $from > $to) {
                throw new WireException(ErrorCode::Invalid);
            }
            $page = $this->activity->entries($school, $p['account_id'], $from, $to, $p['after_seq'], $p['through_seq'], $p['limit']);
            $page['entries'] = array_map(self::entry(...), $page['entries']);

            return new HandlerResult(['result' => $page]);
        });
    }

    public function read(OperationRequest $request): HandlerResult
    {
        return $this->within($request, function (string $school) use ($request): HandlerResult {
            $p = $request->payload;
            $from = $p['from'] === null ? null : new DateTimeImmutable($p['from']);
            $to = $p['to'] === null ? null : new DateTimeImmutable($p['to']);
            $page = $this->activity->entries($school, $p['account_id'], $from, $to, $p['after_seq'], $p['through_seq'], $p['limit']);
            // Reference lookup is account-bound and uses the same immutable frontier, independently of
            // the requested date window/page. Every local read remains bounded by the existing owner API.
            $consume = $p['reference'] === null ? null : $this->consumeEntryId($school, $p['account_id'], $p['reference'], $page['through_seq']);
            $page['entries'] = array_map(self::entry(...), $page['entries']);

            return new HandlerResult(['result' => $page + ['consume_entry_id' => $consume, 'school_holder_id' => $school]]);
        });
    }

    private function consumeEntryId(string $school, string $account, array $reference, int $through): ?string
    {
        $after = 0;
        do {
            $page = $this->activity->entries($school, $account, null, null, $after, $through, 500);
            foreach ($page['entries'] as $entry) {
                if ($entry->entryType === CreditEntryType::Consume && $entry->referenceType === $reference['type'] && $entry->referenceId === $reference['id']) {
                    return $entry->id;
                }
            }
            $after = $page['next_after_seq'];
        } while ($after !== null);

        return null;
    }

    private function within(OperationRequest $request, Closure $read): HandlerResult
    {
        if ($request->scope['owner'] !== 'commerce' || $request->scope['type'] !== 'school' || ! Str::isUuid($request->scope['id'] ?? '')) {
            throw new WireException(ErrorCode::Forbidden);
        }
        try {
            // Financial rows belong to Commerce's store; the logical school/account binding is checked before every page.
            return $this->tenant->runFor(TenantKey::platform(), fn (): HandlerResult => $read($request->scope['id']));
        } catch (AuthorizationException) {
            throw new WireException(ErrorCode::Forbidden);
        } catch (InvalidArgumentException) {
            throw new WireException(ErrorCode::Invalid);
        }
    }

    private static function entry(CreditEntryData $entry): array
    {
        return ['id' => $entry->id, 'account_id' => $entry->accountId, 'prev_entry_id' => $entry->prevEntryId, 'seq' => $entry->seq,
            'delta' => $entry->delta, 'balance_after' => $entry->balanceAfter, 'entry_type' => $entry->entryType->value,
            'created_at' => $entry->createdAt->format('Y-m-d\TH:i:s.uP'), 'reference_type' => $entry->referenceType, 'reference_id' => $entry->referenceId];
    }
}
