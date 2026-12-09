<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Evaluators;

use InvalidArgumentException;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Enums\RuleState;

final class EdufySocialPolicyEvaluator implements FeatureEvaluator
{
    public function id(): string
    {
        return 'edufy.social_policy';
    }

    public function version(): string
    {
        return '1';
    }

    public function validate(array $params, string $schemaVersion): void
    {
        if ($schemaVersion !== '1' || count($params) !== 2
            || ! is_bool($params['clubs_enabled'] ?? null) || ! is_bool($params['showcase_promote_enabled'] ?? null)) {
            throw new InvalidArgumentException('Invalid social policy.');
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
