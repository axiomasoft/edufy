<?php

declare(strict_types=1);

namespace Billing\Database\Seeders;

use Billing\Infrastructure\Tariffler\TutorSecondsMeterDefinition;
use ControLlm\TarifflerBridge\Meters\AiCreditsMeterDefinition;
use DateTimeImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use LogicException;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Funding\ConfigureFunding;

final class TarifflerCatalogSeeder extends Seeder
{
    public const string SPACE = '01920000-0000-7000-8000-000000000001';

    private const array FEATURES = [
        'platform.journal' => [],
        'platform.school_portal' => [],
        'platform.school_crm' => [],
        'community.messenger' => ['edufy.messenger_policy'],
        'community.social' => ['edufy.social_policy'],
        'vaulter.ai.documents' => [],
        'vaulter.ai.sheets' => [],
        'vaulter.collab.realtime' => [],
        'vaulter.editor_pro.review' => [],
        'vaulter.sheets.realtime' => [],
        'tutoring.school_homework_assist' => [],
        'tutoring.private_tutor_access' => [],
        'tutoring.live_sessions' => [null, 'tutor.seconds'],
        'seats.schools' => [null, 'tariffler.seats'],
        'seats.teachers' => [null, 'tariffler.seats'],
        'seats.students' => [null, 'tariffler.seats'],
        'seats.children' => [null, 'tariffler.seats'],
        'storage.vault_bytes' => [null, 'tariffler.storage_bytes'],
        'ai.credits' => ['edufy.ai_credits_policy', 'ai.credits'],
    ];

    private const array FAMILIES = [
        'b2g_ministry' => ['Ministry', 'request_ministry_quota', ['seats.schools']],
        'b2b_public_school' => ['Public school', 'request_ministry_quota', ['seats.teachers', 'seats.students']],
        'b2b_private_school' => ['Private school', 'prompt_topup', ['seats.teachers', 'seats.students']],
        'b2c_parent' => ['Parent', 'prompt_topup', ['seats.children', 'tutoring.school_homework_assist', 'tutoring.private_tutor_access', 'tutoring.live_sessions']],
        'b2c_tutor' => ['Tutor', 'hard_stop', ['tutoring.live_sessions', 'tutoring.private_tutor_access']],
    ];

    public function __construct(private readonly string $space = self::SPACE, private readonly ?Ref $seller = null) {}

    public function run(CatalogStore $catalog, ConfigureFunding $funding, PublishPlanVersion $publish): void
    {
        $db = $catalog->connection();
        $db->transaction(function () use ($db, $catalog, $funding, $publish): void {
            $db->table('trf_spaces')->insertOrIgnore([
                'id' => $this->space,
                'seller_namespace' => $this->seller?->namespace ?? 'edufy',
                'seller_type' => $this->seller?->type ?? 'platform',
                'seller_external_id' => $this->seller?->externalId ?? 'edufy',
                'environment' => config('edufy-billing-host.environment', 'test'),
                'namespace' => 'edufy',
                'space_key' => 'edufy_prod',
            ]);
            $db->table('trf_spaces')->where('id', $this->space)->lockForUpdate()->first();

            $meters = $this->meters($funding);
            $features = [];
            foreach (self::FEATURES as $feature => $definition) {
                $db->table('trf_features')->insertOrIgnore([
                    'space_id' => $this->space,
                    'id' => (string) Str::uuid(),
                    'feature_key' => $feature,
                    'definition_version' => 1,
                    'kind' => isset($definition[1]) ? 'metered' : 'boolean',
                    'requires_context' => true,
                    'handler_id' => $definition[0] ?? 'tariffler.builtin',
                    'handler_version' => '1',
                    'config_schema_ref' => (new Ref('edufy', 'feature_schema', $feature))->key(),
                    'config_schema_version' => '1',
                ]);
                $features[$feature] = $db->table('trf_features')->where([
                    'space_id' => $this->space, 'feature_key' => $feature, 'definition_version' => 1,
                ])->value('id');
            }

            foreach (self::FAMILIES as $family => [$title, $overage, $specific]) {
                $db->table('trf_plans')->insertOrIgnore([
                    'space_id' => $this->space, 'id' => (string) Str::uuid(),
                    'plan_key' => $family, 'family_key' => $family, 'title' => $title,
                ]);
                $planId = $db->table('trf_plans')->where(['space_id' => $this->space, 'plan_key' => $family])->value('id');
                $version = $db->table('trf_plan_versions')->where(['space_id' => $this->space, 'plan_id' => $planId, 'version' => 1])->first();
                if ($version !== null && $version->state !== 'draft') {
                    continue;
                }
                $terms = $this->terms($family, $overage, $specific, $features, $meters);
                $id = $version->id ?? $catalog->createDraft($this->space, $planId, 1, terms: $terms);
                $revision = ($catalog->version($db, $this->space, $id)
                    ?? throw new LogicException('Missing draft for tariff family '.$family))->draft_revision;
                $key = 'edufy:catalog:v1:publish:'.$family;
                $reply = $publish->publish($this->space, $id, $revision, $key,
                    $this->proof(PublishPlanVersion::ACTION, $id, $key, $revision, $publish->input($this->space, $id)));
                if ($reply->rejection !== null) {
                    throw new LogicException('Unable to publish tariff family '.$family.': '.$reply->rejection);
                }
            }
        });
    }

    private function meters(ConfigureFunding $funding): array
    {
        $ids = [];
        foreach ([
            'ai.credits' => new AiCreditsMeterDefinition,
            'tutor.seconds' => new TutorSecondsMeterDefinition,
            'tariffler.seats' => $this->occupancy('tariffler.seats', 'seat', MeterAggregation::SeatOccupancy),
            'tariffler.storage_bytes' => $this->occupancy('tariffler.storage_bytes', 'byte', MeterAggregation::StorageGauge),
        ] as $key => $meter) {
            $version = $meter->version();
            $proof = $this->proof(ConfigureFunding::REGISTER_METER, $key, 'edufy:catalog:v1:meter:'.$key, 0,
                ConfigureFunding::meterInput($version, $meter));
            $reply = $funding->registerMeter($proof, $version, $meter);
            if ($reply->resultCode !== CommandResultCode::Succeeded || $reply->resultRef === null) {
                throw new LogicException('Unable to publish meter '.$key);
            }
            $ids[$key] = $reply->resultRef;
        }

        return $ids;
    }

    private function occupancy(string $id, string $unit, MeterAggregation $aggregation): MeterDefinition
    {
        return new readonly class($id, $unit, $aggregation) implements MeterDefinition
        {
            public function __construct(private string $kind, private string $unit, private MeterAggregation $aggregation) {}

            public function id(): string
            {
                return $this->kind;
            }

            public function version(): string
            {
                return '1';
            }

            public function describe(): array
            {
                return ['unit' => $this->unit, 'scale' => 0, 'aggregation' => $this->aggregation, 'dimension_schema' => []];
            }

            public function validate(array $fact): void
            {
                if ($fact !== []) {
                    throw new \InvalidArgumentException('Occupancy meters use native Tariffler occupancy facts.');
                }
            }

            public function estimate(array $upperBounds, array $params): string
            {
                throw new LogicException('Occupancy does not use additive estimation.');
            }

            public function measure(array $confirmedBreakdown, array $params): string
            {
                throw new LogicException('Occupancy does not use additive measurement.');
            }
        };
    }

    private function terms(string $family, string $overage, array $specific, array $features, array $meters): array
    {
        $terms = [];
        $school = str_starts_with($family, 'b2b_') || $family === 'b2g_ministry';
        foreach (self::FEATURES as $feature => $definition) {
            $meter = $definition[1] ?? null;
            $enabled = in_array($feature, $specific, true) || in_array($feature, ['ai.credits', 'storage.vault_bytes'], true)
                || ($school && ! str_starts_with($feature, 'seats.') && ! str_starts_with($feature, 'tutoring.'));
            $terms[$feature] = [
                'featureId' => $features[$feature],
                'ruleState' => ! $enabled ? RuleState::Denied : ($meter === null ? RuleState::Enabled : RuleState::Unlimited),
                'meterPolicyRef' => $meter === null ? null : new Ref('edufy', 'meter', $meters[$meter]),
                'schemaVersion' => '1',
                'params' => match ($feature) {
                    'community.messenger' => ['max_roster' => 100, 'voice_enabled' => false, 'polls_enabled' => false],
                    'community.social' => ['clubs_enabled' => true, 'showcase_promote_enabled' => false],
                    'ai.credits' => ['allowed_models' => [], 'rate_card_slug' => $family.'-v1', 'overage_ux_mode' => $overage],
                    default => [],
                },
            ];
        }

        return $terms;
    }

    private function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        $source = new Ref('edufy', 'service', 'commerce');

        return new AdminProof($source, $source, $this->space, $action, $resource, $key,
            AdminProof::digest($source, $source, $this->space, $action, $resource, $key, $revision, $input),
            new DateTimeImmutable('+60 seconds'));
    }
}
