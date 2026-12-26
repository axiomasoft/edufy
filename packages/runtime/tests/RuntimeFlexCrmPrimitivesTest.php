<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Kernel\Problem\DomainProblem;
use Edufy\Kernel\Problem\ProblemCategory;
use Edufy\Runtime\Fpm\FpmChildHygieneGuard;
use Edufy\Runtime\Http\ProblemProjector;
use Edufy\Runtime\Observability\OtelPiiRedactor;
use Edufy\Runtime\Operations\OperationPipeline;
use PHPUnit\Framework\TestCase;

final class RuntimeFlexCrmPrimitivesTest extends TestCase
{
    public function test_problem_projector_pii_redactor_pipeline_and_fpm_hygiene(): void
    {
        $problem = new DomainProblem(ProblemCategory::Validation, 'docs.invalid_payload', 'Bad token Bearer abcdefghijklmnop');
        $rfc = (new ProblemProjector)->toRfc9457($problem, 'op-1', 'corr-1');
        self::assertSame(422, $rfc['status']);
        self::assertStringContainsString('[REDACTED:TOKEN]', $rfc['detail']);

        $redacted = OtelPiiRedactor::redact('card 4532 0151 1283 0366 dsn postgresql://u:secret@db/app');
        self::assertStringContainsString('[REDACTED:PAN]', $redacted);
        self::assertStringContainsString('[REDACTED:DSN]', $redacted);

        $out = (new OperationPipeline)->execute(500, static function (): void {}, static fn (): int => 42, static fn (int $v): int => $v * 2);
        self::assertSame(84, $out);

        $guard = new FpmChildHygieneGuard;
        $guard->snapshotBaseline();
        $guard->verifyClean();
    }
}
