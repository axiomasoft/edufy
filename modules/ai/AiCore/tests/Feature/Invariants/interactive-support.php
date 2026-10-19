<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\ResolveConsentCeiling;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** @param list<array{name: string, from: string, to: string}> $edges
 * @return list<string> */
function interactiveLadderViolations(array $edges): array
{
    $violations = [];
    foreach ($edges as $edge) {
        $from = RealtimeMediaMode::from($edge['from'])->rank();
        $to = RealtimeMediaMode::from($edge['to'])->rank();
        if (abs($from - $to) !== 1) {
            $violations[] = $edge['name'].':jump';
        }
        if ($to === RealtimeMediaMode::AudioOnly->rank() && $from !== RealtimeMediaMode::LibraryAssist->rank() && $to < $from) {
            $violations[] = $edge['name'].':audio-before-visual';
        }
    }

    return $violations;
}

function interactiveLiveLadderViolations(): array
{
    return interactiveLadderViolations(edges: MediaModeMachine::topology());
}

/** @return list<string> */
function interactiveSocraticModeSkips(string $source): array
{
    preg_match_all(
        "/if\s*\([^)]*'(hybrid|avatar_stream|library_assist|audio_only)'[^)]*\)\s*\{[^}]*return/s",
        $source,
        $matches,
    );

    return array_values(array_unique($matches[1]));
}

function interactiveUnguardedSolutions(): int
{
    $row = DB::selectOne(<<<'SQL'
        SELECT COUNT(*) AS violations
        FROM ai_vlm_results
        WHERE pedagogy_tag IS DISTINCT FROM 'socratic_guard_hit'
          AND (
            (
              lower(coalesce(current_step, '') || ' ' || coalesce(recognized_text, '')) LIKE '%шаг 1%'
              AND (coalesce(current_step, '') || ' ' || coalesce(recognized_text, '')) ~* '(x|х)\s*=\s*-?[0-9]|ответ:'
            )
            OR (
              coalesce(current_step, '') LIKE '%```%'
              AND coalesce(current_step, '') ~* '\m(function|class|def)\M'
            )
          )
        SQL);

    return (int) ($row->violations ?? 0);
}

/** @param non-empty-list<string> $schoolIds Explicit contexts of the isolated native test. */
function interactiveMediaSessionsWithoutTask(array $schoolIds): int
{
    return interactiveCountedInContexts(schoolIds: $schoolIds, count: fn (): int => AiSession::query()
        ->whereNotNull('realtime_media_mode')
        ->whereIn('status', ['ended', 'aborted', 'expired'])
        ->whereNull('ai_task_id')
        ->count());
}

/** @param non-empty-list<string> $schoolIds Explicit contexts of the isolated native test. */
function interactiveConsentCeilingViolations(array $schoolIds): int
{
    $ceiling = app(ResolveConsentCeiling::class);

    return interactiveCountedInContexts(schoolIds: $schoolIds, count: function () use ($ceiling): int {
        return AiSession::query()
            ->whereIn('realtime_media_mode', ['hybrid', 'avatar_stream'])
            ->get()
            ->filter(function (AiSession $session) use ($ceiling): bool {
                $mode = $session->realtime_media_mode;

                return $mode instanceof RealtimeMediaMode
                    && $mode->rank() > $ceiling->maximum(studentId: $session->student_id)->rank();
            })
            ->count();
    });
}

/** Visits only named test contexts; remote Platform-wide discovery/retention delivery remains pending. */
function interactiveCountedInContexts(array $schoolIds, callable $count): int
{
    if ($schoolIds === []) {
        throw new LogicException('Name at least one native test school; empty discovery is not evidence.');
    }
    $tenant = app(TenantContext::class);
    $total = $tenant->runFor(TenantKey::platform(), $count);
    foreach (array_unique($schoolIds) as $schoolId) {
        $total += $tenant->runFor(new TenantKey('school', $schoolId), $count);
    }

    return $total;
}

/** @return list<string> */
function interactiveVideoGenerationHits(): array
{
    return interactiveVideoGenerationHitsInSource(sources: collect(File::allFiles(dirname(__DIR__, 3).'/src/Application/Interactive'))
        ->map(fn ($file): string => is_string($source = file_get_contents($file->getPathname())) ? $file->getRelativePathname()."\n".$source : '')
        ->implode("\n"));
}

/** @return list<string> */
function interactiveVideoGenerationHitsInSource(string $sources): array
{
    $hits = [];
    foreach (['ContentVideoGen', 'VidGenerationJob', 'video.generate', 'FakeVideoGen'] as $needle) {
        if (str_contains($sources, $needle)) {
            $hits[] = $needle;
        }
    }

    return $hits;
}
