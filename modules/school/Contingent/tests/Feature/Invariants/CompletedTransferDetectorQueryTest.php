<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Invariants;

use Contingent\Domain\Detectors\CompletedTransferHistoricalMismatchQuery;
use Contingent\Domain\Detectors\CoordinatorMembershipMismatchDetector;
use Contingent\Domain\Detectors\IncompleteTransferDetector;
use ReflectionMethod;
use Tests\TestCase;

/** C1.1: moved from tests/Arch. */
final class CompletedTransferDetectorQueryTest extends TestCase
{
    public function test_both_transfer_detectors_delegate_to_shared_query_without_duplicated_sql(): void
    {
        $incompleteSource = file_get_contents((string) (new ReflectionMethod(IncompleteTransferDetector::class, 'ids'))->getFileName());
        $mismatchSource = file_get_contents((string) (new ReflectionMethod(CoordinatorMembershipMismatchDetector::class, 'transferIds'))->getFileName());
        $querySource = file_get_contents((string) (new ReflectionMethod(CompletedTransferHistoricalMismatchQuery::class, 'completedTransferIds'))->getFileName());

        self::assertIsString($incompleteSource);
        self::assertIsString($mismatchSource);
        self::assertIsString($querySource);
        self::assertStringContainsString('CompletedTransferHistoricalMismatchQuery', $incompleteSource);
        self::assertStringContainsString('CompletedTransferHistoricalMismatchQuery', $mismatchSource);
        self::assertStringNotContainsString('DB::table', $incompleteSource);
        self::assertStringNotContainsString('DB::table', $mismatchSource);
        self::assertSame(1, substr_count($querySource, 'idt_student_transfers'));
    }
}
