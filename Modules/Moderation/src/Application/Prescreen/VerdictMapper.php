<?php

declare(strict_types=1);

namespace Moderation\Application\Prescreen;

use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class VerdictMapper
{
    /**
     * @param  array<string, mixed>  $response
     * @return array{state: string, published_body?: string, original_body?: string, case_id?: string, reasons?: list<string>}
     */
    public function mapSync(array $response, string $originalBody): array
    {
        $verdict = $response['verdict'] ?? null;

        return match ($verdict) {
            'allow' => $this->mapAllow(response: $response, originalBody: $originalBody),
            'hold' => $this->mapHold(response: $response),
            'reject' => $this->mapReject(response: $response),
            default => $this->mapHold(response: ['verdict' => 'hold']),
        };
    }

    /**
     * @param  array<string, mixed>  $resolution
     * @return array{state: string, published_body?: string, reasons?: list<string>}
     */
    public function mapResolution(array $resolution, string $originalBody): array
    {
        return match ($resolution['verdict'] ?? null) {
            'allow' => [
                'state' => 'published',
                'published_body' => is_string($resolution['content_out'] ?? null) && $resolution['content_out'] !== ''
                    ? $resolution['content_out']
                    : $originalBody,
            ],
            'reject' => $this->mapReject(response: $resolution),
            default => ['state' => 'held'],
        };
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{state: string, published_body?: string, original_body?: string}
     */
    private function mapAllow(array $response, string $originalBody): array
    {
        $published = is_string($response['content_out'] ?? null) && $response['content_out'] !== ''
            ? $response['content_out']
            : $originalBody;

        return [
            'state' => 'published',
            'published_body' => $published,
            'original_body' => $originalBody,
        ];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{state: string, case_id?: string}
     */
    private function mapHold(array $response): array
    {
        $mapped = ['state' => 'held'];
        if (is_string($response['case_id'] ?? null) && $response['case_id'] !== '') {
            $mapped['case_id'] = $response['case_id'];
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{state: string, reasons: list<string>}
     */
    private function mapReject(array $response): array
    {
        $reasons = $response['reasons'] ?? null;
        if (! is_array($reasons) || $reasons === []) {
            throw ValidationException::withMessages(['reasons' => ['Reject requires non-empty reasons[].']]);
        }

        foreach ($reasons as $reason) {
            if (! is_string($reason) || trim($reason) === '') {
                throw ValidationException::withMessages(['reasons' => ['Reject reasons must be non-empty strings.']]);
            }
        }

        return ['state' => 'rejected', 'reasons' => array_values($reasons)];
    }

    public function assertKnownVerdict(?string $verdict): void
    {
        if ($verdict !== null && ! in_array($verdict, ['allow', 'hold', 'reject'], true)) {
            throw new LogicException('Unknown prescreen verdict must fail-closed to hold.');
        }
    }
}
