<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Evaluators;

use InvalidArgumentException;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Enums\RuleState;

final class EdufyMessengerPolicyEvaluator implements FeatureEvaluator
{
    public function id(): string
    {
        return 'edufy.messenger_policy';
    }

    public function version(): string
    {
        return '1';
    }

    public function validate(array $params, string $schemaVersion): void
    {
        if ($schemaVersion !== '1' || count($params) !== 3
            || ! is_int($params['max_roster'] ?? null) || $params['max_roster'] < 1
            || ! is_bool($params['voice_enabled'] ?? null) || ! is_bool($params['polls_enabled'] ?? null)) {
            throw new InvalidArgumentException('Invalid messenger policy.');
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
