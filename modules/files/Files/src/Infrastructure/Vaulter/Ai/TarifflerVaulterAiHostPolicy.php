<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\SignedRateCardSnapshot;
use ControLLM\Contracts\Signing\Ed25519SnapshotVerifier;
use Files\Infrastructure\Vaulter\Gating\TenantFeatureEntitlementPort;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext as AiCallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;

interface SignedRateCardPricingReader
{
    /**
     * @return array{input_cost_micros_per_million: int, output_cost_micros_per_million: int, card_digest: string}
     */
    public function pricingFor(string $rateCardSlug, string $model): array;
}

final readonly class TarifflerVaulterAiHostPolicy implements HostPolicy
{
    private const array TEXT_COMMANDS = [
        'text.replace_exact@1',
        'text.insert_block@1',
        'text.delete_block@1',
    ];

    private const array SHEET_COMMANDS = [
        'sheet.fill_formula@1',
    ];

    public function __construct(
        private TenantFeatureEntitlementPort $entitlements,
        private SignedRateCardPricingReader $rateCards,
        private string $defaultModel = 'edufy/office-assistant-v1',
    ) {}

    public function profile(AiCallContext $context): HostProfile
    {
        $featureKey = $context->profile === 'sheets' ? 'vaulter.ai.sheets' : 'vaulter.ai.documents';
        $decisions = $this->entitlements->checkMany(
            tenantId: $context->tenantId,
            actorRef: $context->effectiveSubject,
            featureKeys: [$featureKey],
            serviceContexts: ['school_lesson'],
            purpose: 'vaulter_ai.entitlement_check',
            throwOnUnavailable: true,
        );
        $entitlement = $decisions[$featureKey];

        if (! $entitlement['allowed']) {

            return new HostProfile(
                name: $context->profile,
                executor: EdufyResumableOfficeExecutor::KEY,
                providerConnection: 'edufy_aicore_wire',
                commands: [],
                approval: ApprovalMode::Human,
                revision: $context->policyRevision,
                maxTokens: 0,
                maxCostMicros: 0,
                inputCostMicrosPerMillion: 0,
                outputCostMicrosPerMillion: 0,
            );
        }

        $attrs = $entitlement['evaluated_attributes'];
        $defaultCommands = $context->profile === 'sheets' ? self::SHEET_COMMANDS : self::TEXT_COMMANDS;
        $allowedCommands = is_array($attrs['allowed_commands'] ?? null)
            ? array_values(array_intersect($defaultCommands, $attrs['allowed_commands']))
            : $defaultCommands;

        $approval = ($attrs['approval_mode'] ?? 'human') === 'automatic'
            ? ApprovalMode::Automatic
            : ApprovalMode::Human;

        $rateCardSlug = is_string($attrs['rate_card_slug'] ?? null) && $attrs['rate_card_slug'] !== ''
            ? $attrs['rate_card_slug']
            : 'ru-school-standard-2026';
        $model = is_string($attrs['model'] ?? null) && $attrs['model'] !== ''
            ? $attrs['model']
            : $this->defaultModel;

        $pricing = $this->rateCards->pricingFor($rateCardSlug, $model);

        return new HostProfile(
            name: $context->profile,
            executor: EdufyResumableOfficeExecutor::KEY,
            providerConnection: 'edufy_aicore_wire',
            commands: $allowedCommands,
            approval: $approval,
            revision: $context->policyRevision,
            maxTokens: isset($attrs['max_tokens']) ? (int) $attrs['max_tokens'] : 16_384,
            maxCostMicros: isset($attrs['max_cost_micros']) ? (int) $attrs['max_cost_micros'] : 250_000,
            inputCostMicrosPerMillion: $pricing['input_cost_micros_per_million'],
            outputCostMicrosPerMillion: $pricing['output_cost_micros_per_million'],
        );
    }

    /**
     * @return list<string>
     */
    public function allowedCommands(AiCallContext $context, ResourceEntry $resource): array
    {
        if ($resource->writeMode === 'read_only') {
            return [];
        }

        $expectedFeature = match ($resource->resourceType) {
            ResourceType::Text => 'vaulter.ai.documents',
            ResourceType::Sheet => 'vaulter.ai.sheets',
        };
        $resourceAllowlist = match ($resource->resourceType) {
            ResourceType::Text => self::TEXT_COMMANDS,
            ResourceType::Sheet => self::SHEET_COMMANDS,
        };

        $entitlement = $this->entitlements->checkMany(
            tenantId: $context->tenantId,
            actorRef: $context->effectiveSubject,
            featureKeys: [$expectedFeature],
            serviceContexts: ['school_lesson'],
            purpose: 'vaulter_ai.resource_command_check',
            throwOnUnavailable: true,
        )[$expectedFeature];

        if (! $entitlement['allowed']) {
            return [];
        }

        $profile = $this->profile($context);

        return array_values(array_intersect($profile->commands, $resourceAllowlist));
    }

    public function allowsCommand(AiCallContext $context, ResourceEntry $resource, string $command): bool
    {
        return in_array($command, $this->allowedCommands($context, $resource), true);
    }
}

/** Loads the signed, host-provisioned card without storing private issuer keys in Files. */
final readonly class FileRateCardPricingReader implements SignedRateCardPricingReader
{
    public function pricingFor(string $rateCardSlug, string $model): array
    {
        try {
            $path = config('vaulter-ai.rate_card.snapshot_file');
            if (! is_string($path) || ! is_readable($path)) {
                throw new \RuntimeException('Missing rate card.');
            }
            $envelope = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $signed = new SignedRateCardSnapshot(
                $envelope['issuer_id'], $envelope['issuer_key_id'], new \DateTimeImmutable($envelope['issued_at']),
                new \DateTimeImmutable($envelope['valid_until']), $envelope['snapshot_sha256'],
                $envelope['canonical_snapshot_json'], $envelope['signature_base64'],
            );
            $verifier = new Ed25519SnapshotVerifier([
                config('vaulter-ai.rate_card.issuer_id') => [
                    config('vaulter-ai.rate_card.key_id') => config('vaulter-ai.rate_card.issuer_public_key'),
                ],
            ]);
            [$provider, $name] = explode('/', $model, 2) + [1 => ''];
            $snapshot = $verifier->verify($signed, new ModelSpec($provider, $name),
                config('vaulter-ai.rate_card.currency'), config('vaulter-ai.rate_card.credit_scale'), new \DateTimeImmutable);
            if ($snapshot->cardId !== $rateCardSlug || $snapshot->entry === null) {
                throw new \RuntimeException('Rate card or model not found.');
            }
            $entry = $snapshot->entry;

            return [
                'input_cost_micros_per_million' => $entry->textInputMicrosPerMillion,
                'output_cost_micros_per_million' => $entry->textOutputMicrosPerMillion,
                'card_digest' => $signed->snapshotSha256,
            ];
        } catch (\Throwable) {
            throw OfficeException::temporarilyUnavailable('ai.rate_card_unavailable');
        }
    }
}
