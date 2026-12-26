<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use Composer\Autoload\ClassLoader;
use ContentStudio\Domain\Knowledge\R1SummaryArtifact;
use ContentStudio\Domain\Knowledge\SummaryOnlyPassage;
use ContentStudio\Infrastructure\KnowKit\AtomicFormulaGraphemeGuard;
use ContentStudio\Infrastructure\KnowKit\DirectKnowKitRetrievalAdapter;
use ContentStudio\Infrastructure\KnowKit\R1VerbatimOverlapGate;
use DomainException;
use KnowKit\Domain\Layers\DisclosureMode;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TypeError;

/** The isolated AI test harness does not install ContentStudio or the optional KnowKit packages. */
trait LoadsKnowKit
{
    private static ClassLoader $packages;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 5);
        $knowkit = getenv('KNOWKIT_ROOT') ?: $root.'/.private/knowkit';
        self::$packages = new ClassLoader;
        self::$packages->addPsr4('ContentStudio\\', $root.'/modules/content/ContentStudio/src');
        self::$packages->addPsr4('KnowKit\\', $knowkit.'/packages/core/src');
        self::$packages->addPsr4('KnowKit\\ContextCompilers\\', $knowkit.'/packages/context-compilers/src');
        self::$packages->register();
    }

    public static function tearDownAfterClass(): void
    {
        self::$packages->unregister();
    }
}

final class KnowKitSummaryOnlyFiveInvariantsTest extends TestCase
{
    use LoadsKnowKit;

    private const string SCHOOL = 'school:11111111-1111-4111-8111-111111111111';

    private const string FORMULA = 'При x ≠ 0 дробь x/x равна 1';

    private const string ELEVEN_MORE_TOKENS = ' два три четыре пять шесть семь восемь девять десять одиннадцать двенадцать';

    public function test_index_artifact_autoloads_and_round_trips_without_the_source(): void
    {
        self::assertNotFalse(self::$packages->findFile(R1SummaryArtifact::class));
        self::assertTrue(class_exists(R1SummaryArtifact::class));
        $artifact = new R1SummaryArtifact(self::SCHOOL, 'proof', 'A7:2', 7, 'private original', 'Равные части', []);
        $serialized = serialize($artifact);
        self::assertStringNotContainsString('private original', $serialized);
        $restored = unserialize($serialized, ['allowed_classes' => [R1SummaryArtifact::class]]);
        self::assertInstanceOf(R1SummaryArtifact::class, $restored);
        self::assertEquals($artifact, SummaryOnlyPassage::fromIndex($restored)?->summary);
    }

    public function test_filter_precedes_top_k_and_only_the_r1_index_can_affect_ranking(): void
    {
        $adapter = new DirectKnowKitRetrievalAdapter(true, new AtomicFormulaGraphemeGuard);
        $a = R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'A7:2', 7, 'private original', 'Равные части');
        $index = [
            R1VerbatimOverlapGate::build(self::SCHOOL, 'other', 'B', 1, 'secret', 'only-B'),
            R1VerbatimOverlapGate::build('private:11111111-1111-4111-8111-111111111111', 'proof', 'C', 1, 'secret', 'only-B'),
            R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'D', 1, 'secret', 'only-B'),
            R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'A0', 2, 'only-B only-B', 'Другой конспект'),
            $a,
        ];
        $grant = static function (string $id, int $rev): DisclosureMode {
            self::assertNotContains($id, ['B', 'C']);

            return $id === 'D' ? DisclosureMode::MetadataOnly : DisclosureMode::SummaryOnly;
        };
        $expected = [['source_id' => 'A7:2', 'source_rev' => 7, 'emitted_rung' => 'R1', 'text' => 'Равные части']];
        self::assertSame($expected, $adapter->search(self::SCHOOL, 'proof', 'only-B', [$index[0], $index[1], $index[2], $a], $grant, 1, 100));
        self::assertSame($expected, $adapter->search(self::SCHOOL, 'proof', 'части', $index, $grant, 1, 100));
        $alternative = R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'Z', 1, 'source', 'only-B');
        $hits = $adapter->search(self::SCHOOL, 'proof', 'only-B', [$index[3], $alternative], $grant, 1, 100);
        self::assertSame('Z', $hits[0]['source_id']);
        self::assertStringNotContainsString('private original', serialize($a));
    }

    public function test_missing_summary_and_revoked_revision_cannot_disclose_text(): void
    {
        $adapter = new DirectKnowKitRetrievalAdapter(true, new AtomicFormulaGraphemeGuard);
        $row = R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'A7:2', 7, 'secret', 'summary');
        $grants = [DisclosureMode::SummaryOnly, DisclosureMode::IndexOnly];
        $grant = static function () use (&$grants): ?DisclosureMode {
            return array_shift($grants);
        };
        self::assertNull(SummaryOnlyPassage::fromIndex(null));
        self::assertSame([], $adapter->search(self::SCHOOL, 'proof', 'summary', [null, $row], $grant, 1, 50));
        self::assertSame([], $grants);
        $this->expectException(TypeError::class);
        (new ReflectionClass(SummaryOnlyPassage::class))->newInstance('raw R3');
    }

    public function test_any_twelve_token_window_is_rejected_at_build_time(): void
    {
        $eleven = 'один два три четыре пять шесть семь восемь девять десять одиннадцать';
        $source = 'вступление '.$eleven.' двенадцать тринадцать';
        self::assertSame($eleven, R1VerbatimOverlapGate::build(self::SCHOOL, 'p', 'A', 1, $source, $eleven)->text);
        $this->expectException(DomainException::class);
        R1VerbatimOverlapGate::build(self::SCHOOL, 'p', 'A', 1, $source, 'иной текст '.$eleven."\nдвенадцать конец");
    }

    public function test_case_change_does_not_hide_twelve_copied_tokens(): void
    {
        $this->expectException(DomainException::class);
        R1VerbatimOverlapGate::build(self::SCHOOL, 'p', 'A', 1, 'Один'.self::ELEVEN_MORE_TOKENS, 'один'.self::ELEVEN_MORE_TOKENS);
    }

    public function test_decomposed_letter_does_not_hide_twelve_copied_tokens(): void
    {
        $this->expectException(DomainException::class);
        R1VerbatimOverlapGate::build(self::SCHOOL, 'p', 'A', 1, 'май'.self::ELEVEN_MORE_TOKENS, "маи\u{0306}".self::ELEVEN_MORE_TOKENS);
    }

    public function test_formula_and_condition_are_kept_together_and_graphemes_stay_intact(): void
    {
        $guard = new AtomicFormulaGraphemeGuard;
        $intro = "и\u{0306}👩‍🏫 ";
        $text = $intro.self::FORMULA;
        $size = grapheme_strlen($text);
        self::assertIsInt($size);
        self::assertSame("и\u{0306}👩‍🏫", $guard->truncate($text, 2, [self::FORMULA]));
        for ($budget = 3; $budget < $size; $budget++) {
            self::assertSame($intro, $guard->truncate($text, $budget, [self::FORMULA]));
        }
        self::assertSame($text, $guard->truncate($text, $size, [self::FORMULA]));
        $row = R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'A', 1, 'source', $text, [self::FORMULA]);
        $adapter = new DirectKnowKitRetrievalAdapter(true, $guard);
        $hits = $adapter->search(self::SCHOOL, 'proof', 'дробь', [$row], fn () => DisclosureMode::SummaryOnly, 1, $size - 1);
        self::assertSame($intro, $hits[0]['text']);
        $unmarked = R1VerbatimOverlapGate::build(self::SCHOOL, 'proof', 'A', 1, 'source', self::FORMULA);
        self::assertSame([], $adapter->search(self::SCHOOL, 'proof', 'дробь', [$unmarked], fn () => DisclosureMode::SummaryOnly, 1, 15));
    }
}
