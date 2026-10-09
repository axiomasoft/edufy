<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Moderation;

use ContentStudio\Application\Knowledge\Publication\KbPrescreenOutcome;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Contingent\Contracts\PrescreenPort;
use Illuminate\Support\Str;
use Moderation\Application\Prescreen\HeldWithoutCase;
use Platform\Domain\Models\ModelSnapshot;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class KbPrescreenAdapter
{
    public function __construct(
        private PrescreenPort|false|null $prescreen = null,
        private HeldWithoutCase|false|null $heldWithoutCase = null,
    ) {}

    /** @param array<string, mixed> $snapshot */
    public function screen(string $entryId, array $snapshot): KbPrescreenOutcome
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.moderation.kbprescreenadapter.screen');
        $entry = KbEntry::query()->find($entryId);
        if ($entry === null) {
            return KbPrescreenOutcome::reject(reasons: ['kb_entry_missing']);
        }

        $schoolId = $this->resolveSchoolId(snapshot: $snapshot);
        $content = $snapshot['content'] ?? [];
        if (! is_array($content)) {
            return KbPrescreenOutcome::reject(reasons: ['kb_content_invalid']);
        }
        $body = $this->serializeContent(content: ModelSnapshot::assertStringKeys($content));
        $verification = [
            'id' => $entryId,
            'school_id' => $schoolId,
            'surface' => 'unknown',
            'content_ref' => $entryId,
            'body' => $body,
            'original_body' => $body,
            'age_band' => $this->ageBand(snapshot: $snapshot),
            'subject_type' => 'kb_entry',
            'subject_id' => $entryId,
            'minor_surface' => true,
        ];

        $result = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->prescreen, \Contingent\Contracts\PrescreenPort::class)->start(verification: $verification);
        $verdict = is_string($result['verdict'] ?? null) ? $result['verdict'] : 'hold';

        if ($verdict === 'reject') {
            return KbPrescreenOutcome::reject(
                reasons: is_array($result['reasons'] ?? null) ? $result['reasons'] : ['prescreen_rejected'],
            );
        }

        if (($result['unconfigured'] ?? false) === true || $verdict === 'hold' && (! is_string($result['case_id'] ?? null) || $result['case_id'] === '')) {
            $held = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->heldWithoutCase, \Moderation\Application\Prescreen\HeldWithoutCase::class)->enqueue(request: [
                ...$verification,
                'request_id' => is_string($result['request_id'] ?? null) ? $result['request_id'] : (string) Str::uuid7(),
            ]);

            return KbPrescreenOutcome::hold(heldId: $held['held_id'], unconfigured: true);
        }

        return match ($verdict) {
            'allow' => KbPrescreenOutcome::pending(),
            default => KbPrescreenOutcome::hold(heldId: null),
        };
    }

    /** @param array<string, mixed> $snapshot */
    private function resolveSchoolId(array $snapshot): ?string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.moderation.kbprescreenadapter.resolveSchoolId');
        $schoolId = match ($snapshot['scope_type'] ?? null) {
            'org_schools' => is_string($snapshot['scope_id'] ?? null) ? $snapshot['scope_id'] : null,
            'org_classes' => SchoolClass::query()->whereKey($snapshot['scope_id'] ?? null)->value('school_id'),
            default => null,
        };

        return is_string($schoolId) ? $schoolId : null;
    }

    /** @param array<string, mixed> $snapshot */
    private function ageBand(array $snapshot): string
    {
        $min = $snapshot['age_min'] ?? null;
        $max = $snapshot['age_max'] ?? null;

        if (is_int($min) && is_int($max)) {
            return "{$min}-{$max}";
        }

        if (is_int($min)) {
            return "{$min}+";
        }

        if (is_int($max)) {
            return "0-{$max}";
        }

        return 'all';
    }

    /** @param array<string, mixed> $content */
    private function serializeContent(array $content): string
    {
        return json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
