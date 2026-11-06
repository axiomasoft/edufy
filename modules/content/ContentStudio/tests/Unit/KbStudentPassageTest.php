<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit;

use ContentStudio\Domain\Knowledge\ValueObjects\KbContentEnvelope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KbStudentPassageTest extends TestCase
{
    public function test_selection_preserves_the_exact_text_and_original_section_locator(): void
    {
        $text = "  Учебный материал 🌍\n";
        $content = ['schema_version' => 1, 'sections' => [
            ['kind' => 'teacher_only', 'body' => 'Answer key'],
            ['kind' => 'student_safe', 'body' => $text],
            ['kind' => 'unknown', 'body' => 'Unclassified material'],
        ]];
        $envelope = KbContentEnvelope::fromArray($content);

        self::assertSame($text, $envelope->studentPassage(1));
        self::assertNull($envelope->studentPassage(0));
        self::assertNull($envelope->studentPassage(2));
        self::assertSame($content, $envelope->toArray());
    }

    #[DataProvider('deniedSections')]
    public function test_unclassified_private_or_nontext_content_is_not_a_student_passage(string $kind, mixed $body): void
    {
        $envelope = new KbContentEnvelope(1, [['kind' => $kind, 'body' => $body]]);

        self::assertNull($envelope->studentPassage(0));
    }

    public static function deniedSections(): iterable
    {
        yield 'answer key' => ['teacher_only', 'The solution'];
        yield 'unclassified' => ['unknown', 'Unclassified text'];
        yield 'generic text has no student classification' => ['text', 'Plain text'];
        yield 'classification is exact' => ['Student_Safe', 'Plain text'];
        yield 'nested sections are not text' => ['student_safe', ['kind' => 'teacher_only', 'body' => 'The solution']];
        yield 'null' => ['student_safe', null];
        yield 'number' => ['student_safe', 42];
        yield 'boolean' => ['student_safe', true];
        yield 'empty' => ['student_safe', ''];
        yield 'blank' => ['student_safe', " \t\r\n\0"];
        yield 'invalid UTF-8' => ['student_safe', "\xC3\x28"];
    }

    #[DataProvider('passageSizes')]
    public function test_size_is_bounded_in_bytes_without_truncating_text(string $body, bool $allowed): void
    {
        $envelope = new KbContentEnvelope(1, [['kind' => 'student_safe', 'body' => $body]]);

        self::assertSame($allowed ? $body : null, $envelope->studentPassage(0));
    }

    public static function passageSizes(): iterable
    {
        yield 'ASCII at limit' => [str_repeat('a', 4096), true];
        yield 'ASCII over limit' => [str_repeat('a', 4097), false];
        yield 'Cyrillic at byte limit' => [str_repeat('я', 2048), true];
        yield 'Cyrillic over byte limit' => [str_repeat('я', 2049), false];
        yield 'emoji at byte limit' => [str_repeat('🌍', 1024), true];
        yield 'emoji over byte limit' => [str_repeat('🌍', 1025), false];
    }

    #[DataProvider('unsupportedVersions')]
    public function test_unknown_envelope_versions_cannot_release_text(int $version): void
    {
        $envelope = new KbContentEnvelope($version, [['kind' => 'student_safe', 'body' => 'Text']]);

        self::assertNull($envelope->studentPassage(0));
    }

    public static function unsupportedVersions(): iterable
    {
        yield 'negative' => [-1];
        yield 'zero' => [0];
        yield 'future version' => [2];
    }

    public function test_section_bounds_do_not_fall_back_to_another_section(): void
    {
        $sections = array_fill(0, 257, ['kind' => 'student_safe', 'body' => 'Safe section']);
        $envelope = new KbContentEnvelope(1, $sections);

        self::assertSame('Safe section', $envelope->studentPassage(255));
        self::assertNull($envelope->studentPassage(-1));
        self::assertNull($envelope->studentPassage(256));
        self::assertNull((new KbContentEnvelope(1, []))->studentPassage(0));
    }
}
