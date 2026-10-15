<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use LogicException;

/**
 * C4.1: the platform DataLifecycleRegistry and its UncoveredPersonalDataDetector are platform-owned (wire pending).
 * What a commerce module owns is its declaration: its service provider registers policies and erasure contours in the
 * service-local LocalLifecycleRegistry (edufy/kernel), which the platform later reads. registry() reads that
 * declaration directly; "uncovered" = a model without an erasure contour (retain contours carry the retention basis).
 * Shared by Billing and Marketplace (same service).
 */
final class LocalLifecycle
{
    public static function registry(): object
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
                        return preg_match('/Retain(Erasure)?Handler$/', $this->declaration['handler']) === 1 ? 'retain' : 'erase';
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
}
