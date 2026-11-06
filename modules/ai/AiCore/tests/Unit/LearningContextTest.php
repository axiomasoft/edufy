<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Lessons\LessonIntent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LearningContextTest extends TestCase
{
    public function test_current_user_context_round_trips_without_runtime_or_mastery_fields(): void
    {
        $context = new LearningContext(new LessonIntent('Цель', 'guide'), 'Моя попытка', 'Следующий шаг');
        self::assertEquals($context, LearningContext::fromArray(array_reverse($context->toArray(), true)));
        self::assertSame(['version', 'goal', 'mode', 'checkpoint', 'next_step'], array_keys($context->toArray()));
        self::assertSame('Моя попытка', $context->checkpoint);
        self::assertSame('Следующий шаг', $context->nextStep);
    }

    public function test_optional_text_is_normalized_and_can_be_explicitly_cleared(): void
    {
        $context = new LearningContext(new LessonIntent('Цель', 'practice'), "\u{00a0}\n", " Шаг \n");
        self::assertNull($context->checkpoint);
        self::assertSame('Шаг', $context->nextStep);
        self::assertNull((new LearningContext($context->intent))->nextStep);
    }

    public function test_optional_unicode_text_is_bounded_by_code_points(): void
    {
        $text = str_repeat('🌍', 4000);
        $context = new LearningContext(new LessonIntent('Цель', 'explain'), $text, $text);
        self::assertSame($text, $context->checkpoint);
        self::assertSame($text, $context->nextStep);
    }

    public static function invalidText(): array
    {
        return [["\xff", null], [null, "\xff"], [str_repeat('я', 4001), null], [null, str_repeat('я', 4001)]];
    }

    #[DataProvider('invalidText')]
    public function test_malformed_or_oversized_optional_fields_are_rejected(?string $checkpoint, ?string $nextStep): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LearningContext(new LessonIntent('Цель', 'guide'), $checkpoint, $nextStep);
    }

    public static function invalidStored(): array
    {
        $value = (new LearningContext(new LessonIntent('Цель', 'guide')))->toArray();

        return [[$value + ['mastery' => true]], [array_diff_key($value, ['checkpoint' => true])],
            [array_replace($value, ['version' => '1'])], [array_replace($value, ['checkpoint' => []])],
            [array_replace($value, ['next_step' => true])], [array_replace($value, ['goal' => ' Цель '])],
            [array_replace($value, ['mode' => 'full_solution'])]];
    }

    #[DataProvider('invalidStored')]
    public function test_invalid_noncanonical_or_expanded_saved_context_is_not_silently_accepted(array $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        LearningContext::fromArray($value);
    }
}
