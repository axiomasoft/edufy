<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use WeakMap;

final class CreditPolicyHandlers
{
    private readonly WeakMap $actors;

    public function __construct(
        private readonly EdufyAuthorityVerifier $authority,
        private readonly CatalogStore $catalog,
        private readonly ConfigureFunding $funding,
        private readonly PublishPlanVersion $publish,
    ) {
        $this->actors = new WeakMap;
    }

    public function authorize(OperationRequest $request): string
    {
        if ($request->payload['feature_key'] !== 'ai.credits'
            || (in_array($request->payload['action'], ['read', 'set_rate_card'], true) && $request->scope['type'] !== 'platform')) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $subject = isset($request->payload['subject_ref']) ? TariffManageHandlers::ref($request->payload['subject_ref']) : null;

        return $this->actors[$request] = $this->authority->authorizeManagement($request, $subject, $request->payload['action'] === 'read');
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $actor = $this->actors[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $space = config('tariffler.space_id');
        if ($request->payload['action'] === 'set_rate_card') {
            return $this->replaceRateCard($request, $actor, $space);
        }

        $payload = $request->payload;
        $db = $this->catalog->connection();
        if ($payload['action'] === 'read' && isset($payload['plan_version_id'])) {
            $version = $this->catalog->version($db, $space, $payload['plan_version_id']);
            if ($version === null || $version->state !== 'published') {
                throw new WireException(ErrorCode::NotFound);
            }
            $term = $this->catalog->termRows($db, $space, $version->id, 'ai.credits')[0] ?? throw new WireException(ErrorCode::NotFound);
            $slug = $this->catalog->termView($term)->params['rate_card_slug'] ?? throw new WireException(ErrorCode::NotFound);

            return new HandlerResult(['result' => ['plan_version_id' => $version->id, 'rate_card_slug' => $slug]], revision: $version->version);
        }
        $binding = $db->table('trf_pool_bindings as b')->join('trf_meters as m', static fn ($join) => $join
            ->on('m.space_id', '=', 'b.space_id')->on('m.id', '=', 'b.meter_id'))
            ->where(['b.space_id' => $space, 'b.id' => $payload['binding_id'], 'm.meter_key' => 'ai.credits'])
            ->whereRaw('upper_inf(b.known) AND b.valid @> statement_timestamp()')
            ->first(['b.*', $db->raw('upper(b.valid) AS valid_until')]);
        if ($binding === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        if ($payload['action'] === 'read') {
            $result = ['binding_id' => $binding->id];
            if ($binding->sublimit_minor !== null) {
                $rules = json_decode($binding->sublimit_calendar_rules, true, flags: JSON_THROW_ON_ERROR);
                $result += ['sublimit_minor' => (string) $binding->sublimit_minor, 'timezone' => $rules['timezone']];
                $period = $rules['cadence'] ?? 'monthly';
                if (in_array($period, ['daily', 'weekly', 'monthly', 'academic_year'], true)) {
                    $result['calendar_period'] = $period;
                }
            }

            return new HandlerResult(['result' => $result], revision: $binding->revision);
        }
        $subject = TariffManageHandlers::ref($payload['subject_ref']);
        $scope = Ref::fromKey($binding->scope_ref);
        $target = isset($payload['target_ref']) ? TariffManageHandlers::ref($payload['target_ref']) : $subject;
        $ownedBinding = $scope?->key() === $subject->key() || $db->table('trf_assignment_revisions')
            ->where(['space_id' => $space, 'assignment_id' => $binding->assignment_id])
            ->whereRaw('upper_inf(known) AND valid @> statement_timestamp() AND subject_ref = ?::jsonb', [$subject->key()])
            ->exists();
        if (! $ownedBinding || $scope?->key() !== $target->key() || $scope?->type !== $payload['target_level']) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $revision = $request->expectedRevision ?? throw new WireException(ErrorCode::Invalid);
        $clear = $payload['action'] === 'clear_sublimit';
        if (! $clear && ! $payload['hard_stop']) {
            throw new WireException(ErrorCode::Invalid);
        }
        $cap = $clear ? null : $payload['sublimit_minor'];
        $calendar = $clear ? null : new FundingCalendar(new Ref('edufy', 'calendar', $payload['calendar_period']), '1',
            $payload['timezone'], cadence: $payload['calendar_period']);
        $args = [$binding->assignment_id, Ref::fromKey($binding->included_basis_ref), $binding->coverage_selector,
            $scope, $binding->meter_id, $binding->pool_id, new DateTimeImmutable,
            $binding->valid_until === null ? null : new DateTimeImmutable($binding->valid_until),
            $clear ? null : ($binding->sublimit_key ?? $binding->binding_key), $cap, $calendar,
            $this->funding->bindingPools($db, $space, $binding), $binding->scope_mode];
        $proof = TariffManageHandlers::proof($request, $actor, ConfigureFunding::BIND_POOL, $binding->binding_key, $revision,
            ConfigureFunding::bindingInput(...$args));
        $result = $this->funding->bindPool($proof, $revision, ...$args);
        if ($result->resultCode !== CommandResultCode::Succeeded) {
            throw new WireException(ErrorCode::Conflict);
        }

        return new HandlerResult(['result' => [
            'binding_id' => $result->resultRef, 'sublimit_minor' => $cap ?? '0',
            'calendar_period' => $payload['calendar_period'], 'timezone' => $payload['timezone'],
        ]], revision: $revision + 1);
    }

    private function replaceRateCard(OperationRequest $request, string $actor, string $space): HandlerResult
    {
        $db = $this->catalog->connection();
        $spaceRow = $db->table('trf_spaces')->where('id', $space)->lockForUpdate()->first();
        $base = $this->catalog->version($db, $space, $request->payload['plan_version_id']);
        $subject = TariffManageHandlers::ref($request->payload['subject_ref']);
        $family = $base === null ? null : $db->table('trf_plans')->where(['space_id' => $space, 'id' => $base->plan_id])->value('family_key');
        $allowed = match ($subject->type) {
            'school' => ['b2b_public_school', 'b2b_private_school'],
            'ministry' => ['b2g_ministry'],
            'parent' => ['b2c_parent'],
            'tutor' => ['b2c_tutor'],
            default => [],
        };
        if ($spaceRow === null || $base === null || $base->state !== 'published' || ! in_array($family, $allowed, true)
            || $base->version !== $request->expectedRevision) {
            throw new WireException(ErrorCode::Conflict);
        }
        $latest = $db->table('trf_plan_versions')->where(['space_id' => $space, 'plan_id' => $base->plan_id])->max('version');
        if ((int) $latest !== $base->version) {
            throw new WireException(ErrorCode::Conflict);
        }
        $row = $this->catalog->termRows($db, $space, $base->id, 'ai.credits')[0] ?? throw new WireException(ErrorCode::NotFound);
        $term = $this->catalog->termView($row);
        $slug = $request->payload['rate_card_slug'];
        $id = $this->catalog->createDraft($space, $base->plan_id, $base->version + 1, $base->id, ['ai.credits' => [
            'featureId' => $term->featureId, 'ruleState' => $term->ruleState, 'limitMinor' => $term->limitMinor,
            'overridePolicy' => $term->overridePolicy, 'meterPolicyRef' => $term->meterPolicyRef,
            'schemaVersion' => $term->schemaVersion, 'params' => array_replace($term->params, ['rate_card_slug' => $slug]),
        ]]);
        $draft = $this->catalog->version($db, $space, $id) ?? throw new WireException(ErrorCode::Unavailable);
        $revision = $draft->draft_revision;
        $proof = TariffManageHandlers::proof($request, $actor, PublishPlanVersion::ACTION, $id, $revision, $this->publish->input($space, $id));
        $reply = $this->publish->publish($space, $id, $revision, $request->operationId, $proof);
        if ($reply->rejection !== null) {
            // WireKernel rolls back 5xx owner responses, including the draft made above.
            throw new WireException(ErrorCode::Unavailable);
        }

        return new HandlerResult(['result' => ['plan_version_id' => $id, 'rate_card_slug' => $slug]], revision: $base->version + 1);
    }
}
