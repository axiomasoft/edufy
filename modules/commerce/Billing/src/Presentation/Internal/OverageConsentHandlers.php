<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\MinorUnits;
use WeakMap;

final class OverageConsentHandlers
{
    private readonly WeakMap $plans;

    public function __construct(
        private readonly EdufyAuthorityVerifier $authority,
        private readonly ConfigureFunding $funding,
        private readonly CatalogStore $catalog,
        private readonly BillingRouteSupport $billingRoute,
    ) {
        $this->plans = new WeakMap;
    }

    public function authorize(OperationRequest $request): string
    {
        $payload = $request->payload;
        $read = $payload['action'] === 'read';
        $payer = TariffManageHandlers::ref($payload['payer_ref'] ?? ($request->scope['type'].':'.$request->scope['id']));
        if (! in_array($payer->type, ['school', 'ministry'], true) || $payload['feature_key'] !== 'ai.credits') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $actor = $this->authority->authorizeManagement($request, $payer, $read);
        if ($read) {
            $this->plans[$request] = [$actor, $payer];

            return $actor;
        }

        $revocation = $payload['action'] === 'revoke';
        if (! $revocation && $payer->type === 'school' && $this->authority->schoolProfile($payer->externalId)['billing_mode'] === 'ministry_delegated') {
            throw new WireException(ErrorCode::Forbidden);
        }

        $space = config('tariffler.space_id');
        $meter = $this->catalog->connection()->table('trf_meters')->where([
            'space_id' => $space, 'meter_key' => 'ai.credits', 'version' => '1',
        ])->value('id') ?? throw new WireException(ErrorCode::Unavailable);
        $price = $route = null;
        if (! $revocation && $payload['overage_ux_mode'] === 'postpaid') {
            $priceId = $payload['price_ref'] ?? null;
            if ($priceId === null) {
                throw new WireException(ErrorCode::Invalid);
            }
            $price = new Ref('billium', 'price', $priceId);
            $route = $this->billingRoute->qualify($payer, $meter, 'credit', $price)
                ?? throw new WireException(ErrorCode::Unavailable);
        }
        $this->plans[$request] = [$actor, $payer, $meter, $price, $route];

        return $actor;
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $plan = $this->plans[$request] ?? throw new WireException(ErrorCode::Forbidden);
        if ($request->payload['action'] === 'read') {
            $payer = $plan[1];
            // Segment one is the configured revision. Other segments preserve earlier effective intervals.
            $row = $this->catalog->connection()->table('trf_consents')->where([
                'space_id' => config('tariffler.space_id'), 'consent_key' => $payer->type.':'.$payer->externalId.':ai.credits',
                'segment' => 1,
            ])->orderByDesc('revision')->select(['id', 'revision', 'cap_minor', 'mode'])
                ->selectRaw("CASE WHEN upper_inf(valid) THEN 'revoked' ELSE 'active' END AS status")->first()
                ?? throw new WireException(ErrorCode::NotFound);

            return new HandlerResult(['result' => ['consent_id' => $row->id, 'status' => $row->status,
                'cap_minor' => (string) $row->cap_minor, 'overage_ux_mode' => $row->mode]], revision: $row->revision);
        }
        [$actor, $payer, $meter, $price, $route] = $plan;
        $payload = $request->payload;
        $db = $this->catalog->connection();
        $profile = $db->table('commerce.bil_billing_profiles as p')
            ->join('commerce.bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where(['p.id' => $payload['billing_profile_id'], 'e.owner_type' => $payer->type, 'e.owner_id' => $payer->externalId])
            ->whereNull('p.archived_at')->first(['p.version', 'e.status', 'p.billium_account_ref']);
        $revocation = $payload['action'] === 'revoke';
        if ($profile === null || (! $revocation && $profile->status !== 'verified')
            || ($route !== null && ($route->validUntil <= new DateTimeImmutable
                || $route->commercialMapping['billingAccountRef'] !== $profile->billium_account_ref))) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $revision = $request->expectedRevision ?? throw new WireException(ErrorCode::Invalid);
        $resource = $payload['payer_ref'].':ai.credits';
        if (isset($payload['consent_id']) && ! $db->table('trf_consents')->where([
            'space_id' => config('tariffler.space_id'), 'id' => $payload['consent_id'], 'consent_key' => $resource,
        ])->exists()) {
            throw new WireException(ErrorCode::NotFound);
        }
        if ($revocation && $revision === 0) {
            throw new WireException(ErrorCode::Invalid);
        }
        $from = new DateTimeImmutable($payload['valid_from']);
        $now = new DateTimeImmutable;
        $from = $revocation && $from > $now ? $now : $from;
        $until = $revocation ? null : new DateTimeImmutable($payload['valid_to']);
        if ($until !== null && $until <= $from) {
            throw new WireException(ErrorCode::Invalid);
        }
        $cap = $revocation ? '0' : MinorUnits::validate($payload['cap_minor']);
        $mode = $revocation ? 'hard_stop' : $payload['overage_ux_mode'];
        $evidence = new Ref('edufy', 'wire_command', $request->operationId);
        $agreement = new Ref('edufy', 'billing_profile', $payload['billing_profile_id']);
        $calendar = new FundingCalendar(new Ref('edufy', 'calendar', 'monthly'), '1', 'Europe/Moscow');
        $component = new Ref('edufy', 'feature', 'ai.credits');
        $args = [$resource, $payer, $payer, new Ref('edufy', 'user', $actor), $agreement, (string) $profile->version,
            $component, $meter, 'credit', $cap, $calendar, $mode, $evidence,
            hash('sha256', $request->operationId.'|'.$actor.'|'.$resource), $from, $until, $price, $route?->version];

        $proof = TariffManageHandlers::proof($request, $actor, ConfigureFunding::SET_CONSENT, $resource, $revision,
            ConfigureFunding::consentInput(...$args));
        $reply = $this->funding->setConsent($proof, $revision, ...$args);
        if ($reply->resultCode !== CommandResultCode::Succeeded) {
            throw new WireException(ErrorCode::Conflict);
        }

        return new HandlerResult(['result' => [
            'consent_id' => $reply->resultRef, 'status' => $revocation ? 'revoked' : 'active',
            'cap_minor' => $cap, 'overage_ux_mode' => $mode,
        ]], revision: $revision + 1);
    }
}
