<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

/*
 * C4.1: the platform DataLifecycleRegistry and its UncoveredPersonalDataDetector are platform-owned (wire pending).
 * What Billing owns is its declaration: BillingServiceProvider registers policies and erasure contours in the
 * service-local LocalLifecycleRegistry (edufy/kernel), which the platform later reads. These cases assert that
 * declaration directly; "uncovered" = a model without an erasure contour (retain contours carry the retention basis).
 */
function billingLifecycle(): object
{
    $local = app(LocalLifecycleRegistry::class);

    return new class($local)
    {
        public function __construct(private LocalLifecycleRegistry $local) {}

        /**
         * Billing declares no RetentionPolicy class: its carriers are retain-only erasure contours whose retention basis
         * the platform registry turns into the policy (mechanism retain, guards = basis). Same facts, read locally.
         */
        public function policyFor(string $model): object
        {
            $policy = $this->local->policyClass($model);
            if ($policy !== null) {
                return app($policy);
            }
            $contour = $this->local->erasureContour($model) ?? throw new LogicException("No retention policy: {$model}");
            $declaration = $this->local->snapshot()['erasures'][$contour];

            return new class($model, $declaration)
            {
                public function __construct(private string $model, private array $declaration) {}

                public function model(): string
                {
                    return $this->model;
                }

                public function mechanism(): string
                {
                    return str_ends_with($this->declaration['handler'], 'RetainHandler') ? 'retain' : 'erase';
                }

                /** @return list<string> */
                public function guards(): array
                {
                    return array_values(array_filter([$this->declaration['retention_basis']]));
                }
            };
        }

        public function erasureFor(string $model): ErasureHandler
        {
            $contour = $this->local->erasureContour($model) ?? throw new LogicException("No erasure contour: {$model}");

            return app($this->local->snapshot()['erasures'][$contour]['handler']);
        }

        /** @param list<string> $models @return list<string> */
        public function uncovered(array $models): array
        {
            return array_values(array_filter($models, fn (string $m): bool => $this->local->erasureContour($m) === null));
        }
    };
}

describe('BillingInvariants D53 lifecycle registry', function (): void {
    it('covers every Billing personal-data model with retention and erasure handlers', function (): void {
        $registry = billingLifecycle();
        $models = [
            CreditAccount::class,
            Invoice::class,
            Payment::class,
        ];

        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->model())->toBe($model)
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }

        expect($registry->uncovered($models))->toBe([]);
    });

    it('covers the append-only credit entry carrier with a named retain basis', function (): void {
        $registry = billingLifecycle();

        expect($registry->policyFor(model: CreditEntry::class)->model())->toBe(CreditEntry::class)
            ->and($registry->erasureFor(model: CreditEntry::class))->toBeInstanceOf(ErasureHandler::class)
            ->and($registry->policyFor(model: CreditEntry::class)->mechanism())->toBe('retain')
            ->and(implode(' ', $registry->policyFor(model: CreditEntry::class)->guards()))->toContain('DP-08')
            ->and(implode(' ', $registry->policyFor(model: CreditEntry::class)->guards()))->not->toContain('ст. 29');
    });

    it('names the P0.13 gap for payer carriers instead of an invented statute', function (): void {
        $registry = billingLifecycle();

        foreach ([CreditAccount::class, Invoice::class, Payment::class] as $model) {
            $basis = implode(' ', $registry->policyFor(model: $model)->guards());

            expect($basis)->toContain('P0.13')
                ->and($basis)->not->toContain('402-ФЗ')
                ->and($basis)->not->toContain('ст. 29');
        }
    });
});
