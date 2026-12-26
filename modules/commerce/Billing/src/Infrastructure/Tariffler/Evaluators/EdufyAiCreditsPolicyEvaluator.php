<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Evaluators;

use Billing\Domain\Enums\OverageMode;
use InvalidArgumentException;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Enums\RuleState;

final class EdufyAiCreditsPolicyEvaluator implements FeatureEvaluator
{
    /** @var list<string> */
    public const array OVERAGE_MODES = [
        OverageMode::HardStop->value,
        OverageMode::PromptTopup->value,
        OverageMode::Postpaid->value,
        OverageMode::RequestMinistryQuota->value,
    ];

    public function id(): string
    {
        return 'edufy.ai_credits_policy';
    }

    public function version(): string
    {
        return '1';
    }

    public function validate(array $params, string $schemaVersion): void
    {
        $models = $params['allowed_models'] ?? null;
        $rate = $params['rate_card_slug'] ?? null;
        if ($schemaVersion !== '1' || count($params) !== 3 || ! is_array($models) || ! array_is_list($models)
            || ! array_all($models, static fn (mixed $model): bool => is_string($model) && trim($model) !== '')
            || count(array_unique($models)) !== count($models)
            || ! is_string($rate) || ! preg_match('/\A[a-z0-9][a-z0-9_.-]{0,119}\z/', $rate)
            || ! in_array($params['overage_ux_mode'] ?? null, self::OVERAGE_MODES, true)) {
            throw new InvalidArgumentException('Invalid AI credits policy.');
        }
    }

    public function evaluate(PlanTermView $term, array $overrides, array $context): FeatureEvaluation
    {
        $this->validate($term->params, $term->schemaVersion);
        $decision = (new BuiltinFeatureEvaluator)->evaluate($term, $overrides, $context);

        return new FeatureEvaluation($decision->ruleState, $decision->limitMinor,
            $decision->ruleState === RuleState::Denied ? [] : $term->params);
    }
}
