<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\Run\SettleRunExecution;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use ControLLM\Ledger\ReservationCoordinator;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WeakMap;

final readonly class ControLlmHandlers
{
    public function __construct(private ?WireClient $identity) {}

    public function bind(HandlerRegistry $handlers): void
    {
        foreach (['rate_cards.list','spend.read','reconciliations.list'] as $op) {
            $handlers->bind('ai.controllm.'.$op, function ($r) use ($op) {
                $this->authorize($r);
                return new HandlerResult(['result' => $this->read($op, $r)]);
            });
        }
        $actors = new WeakMap;
        $results = new WeakMap;
        $authorize = function ($r) use ($actors) {
            return $actors[$r] = $this->authorize($r);
        };
        $handlers->bind('ai.controllm.rate_cards.upsert', function ($r) use ($actors) {
            $signed = $r->payload['rate_card_snapshot_signed'];
            app(RateCardAdminService::class)->upsert($signed, $actors[$r]);
            return new HandlerResult(['result' => ['snapshot_sha256' => $signed['snapshot_sha256']]]);
        }, $authorize);
        $handlers->bind('ai.controllm.reconciliations.resolve', fn ($r) => new HandlerResult(['result' => $results[$r]]), $authorize,
            function ($r) use ($actors, $results) {
                $results[$r] = $this->resolve($r, $actors[$r]);
            });
    }

    private function authorize(OperationRequest $r): string
    {
        $key = RunScope::key($r);
        if (! $r->actorCredential || $this->identity === null || DB::transactionLevel() !== 0 || $r->caller->service !== 'admin'
            || ($key->type === 'school' && ($r->payload['school_id'] ?? null) !== $key->id)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $ctx = static fn (string $purpose) => new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose], actorCredential: $r->actorCredential);
        $principal = $this->identity->call('identity.principals.validate', ['audience' => 'ai'], $ctx('principals.validate'));
        $actor = $principal->data['result']['account_id'] ?? null;
        if (! $principal->ok() || ! Str::isUuid($actor)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $grant = $this->identity->call('identity.global_grants.evaluate', ['actor_id' => $actor, 'permission' => 'platform.administer'],
            $ctx('global_grants.evaluate'));
        if (! $grant->ok() || ($grant->data['result']['allowed'] ?? null) !== true) {
            throw new WireException(ErrorCode::Forbidden);
        }
        return $actor;
    }

    private function read(string $op, OperationRequest $r): array
    {
        $p = $r->payload;
        if ($op === 'rate_cards.list') {
            return ['items' => DB::table('cllm_rate_cards')->orderBy('slug')->orderByDesc('version')->limit($p['limit'])->get(['id','slug','digest'])->all()];
        }
        $query = DB::table('cllm_metering_records');
        if (isset($p['school_id'])) {
            $query->where('tenant_ref', $p['school_id']);
        }
        if ($op === 'spend.read') {
            return ['school_id' => $p['school_id'], 'settled_credits_minor' => (string) $query->sum('settled_credits_minor')];
        }
        $query->whereIn('state', $p['states'] ?? ['unknown', 'abandoned_unknown', 'settled_conservative', 'refund_pending', 'overdraft_pending']);
        if (isset($p['cursor'])) {
            if (! Str::isUuid($p['cursor'])) {
                throw new WireException(ErrorCode::Invalid);
            }
            $query->where('call_id', '>', $p['cursor']);
        }
        $page = $query->orderBy('call_id')->limit($p['limit'] + 1)->get();
        $items = [];
        foreach ($page->take($p['limit']) as $row) {
            $items[] = ['record_id' => $row->call_id, 'school_id' => $row->tenant_ref, 'logical_request_id' => $row->logical_request_id,
                'state' => $row->state, 'reserved_credits_minor' => $row->reserved_credits_minor, 'settled_credits_minor' => $row->settled_credits_minor ?? '0',
                'overdraft_credits_minor' => $row->overdraft_credits_minor, 'refunded_credits_minor' => $row->refunded_credits_minor,
                'absorbed_credits_minor' => $row->absorbed_credits_minor, 'updated_at' => (new \DateTimeImmutable($row->updated_at))->format(DATE_ATOM)];
        }
        return ['items' => $items, 'next_cursor' => $page->count() > $p['limit'] ? end($items)['record_id'] : null];
    }

    private function resolve(OperationRequest $r, string $actor): array
    {
        $p = $r->payload;
        $row = DB::table('cllm_metering_records')->where('call_id', $p['record_id'])->first() ?? throw new WireException(ErrorCode::NotFound);
        $coordinator = app(ReservationCoordinator::class);
        if ($p['action'] === 'absorb_platform') {
            $coordinator->markPlatformAbsorbed($row->call_id, $actor, $p['resolution_note'],
                $p['provider_receipt_sha256'] ?? throw new WireException(ErrorCode::Invalid));
        } else {
            app(TenantContext::class)->runFor(new TenantKey('school', $row->tenant_ref), function () use ($row, $p, $coordinator) {
                $intent = AiRunIntent::query()->where('school_id', $row->tenant_ref)->findOrFail($row->call_id);
                $execution = AiRunExecution::query()->where('school_id', $row->tenant_ref)->where('task_id', $intent->task_id)->firstOrFail();
                $proof = app(SettleRunExecution::class)->receipt($intent, $execution, $p['provider_receipt_sha256'] ?? null)
                    ?? throw new WireException(ErrorCode::Conflict);
                if ($p['action'] === 'apply_verified_receipt' || $p['action'] === 'retry_refund' && $row->state === 'refund_pending'
                    || $p['action'] === 'retry_overdraft' && $row->state === 'overdraft_pending') {
                    $coordinator->reconcileLateReceipt($row->call_id, $proof);
                } else {
                    throw new WireException(ErrorCode::Conflict);
                }
            });
        }
        $latest = DB::table('cllm_metering_records')->where('call_id', $row->call_id)->firstOrFail();
        return ['record_id' => $row->call_id, 'state' => $latest->state, 'resolved_at' => (new \DateTimeImmutable($latest->updated_at))->format(DATE_ATOM)];
    }
}
