<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use DomainException;
use Edufy\Testing\ServiceTestCase;

final class UnmeteredPaymentGuardTest extends ServiceTestCase
{
    public function test_explicit_free_decision_is_independent_of_cost(): void
    {
        $task = new AiTask(['pricing_decision' => 'free', 'credits_cost' => '9.0000']);
        (new UnmeteredPaymentGuard)->assertAdmittedForPublication($task, null);
        self::assertSame('free', $task->getAttribute('pricing_decision'));
    }

    public function test_unknown_paid_and_contradictory_intent_never_publish_even_at_zero_cost(): void
    {
        foreach (['paid', null, 'FREE', '', false, 0, 'free'] as $decision) {
            $task = new AiTask(['pricing_decision' => $decision, 'credits_cost' => '0.0000']);
            try {
                (new UnmeteredPaymentGuard)->assertAdmittedForPublication($task, $decision === 'free' ? new AiRunIntent : null);
                self::fail('Unmetered publication should have failed');
            } catch (DomainException $error) {
                self::assertSame('PAID_PROFILE_NOT_ENABLED', $error->getMessage());
            }
        }
    }
}
