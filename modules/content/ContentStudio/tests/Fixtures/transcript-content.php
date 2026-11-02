<?php

declare(strict_types=1);

use ContentStudio\Application\ChatTranscript\ContentVisibility;
use ContentStudio\Application\Knowledge\Publication\ArchiveEntry;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('content');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$value = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    if ($input['action'] === 'diagnose') {
        try {
            return ['read' => app(ContentVisibility::class)->read(
                $input['actor'], $input['learner'], $input['class'], $input['id'], 0, null, 'transcript.export',
                (string) getenv('TEST_CONTENT_ACTOR_CREDENTIAL'))];
        } catch (Throwable $error) {
            return ['error' => $error::class, 'message' => $error->getMessage(), 'line' => $error->getFile().':'.$error->getLine()];
        }
    }

    if ($input['action'] === 'create') {
        $topic = KbTopic::factory()->create();
        $entry = KbEntry::factory()->create(['topic_id' => $topic->id, 'created_by' => $input['actor'],
            'scope_type' => 'org_schools', 'scope_id' => $input['school'], 'age_min' => 7, 'age_max' => 17,
            'content' => ['schema_version' => 1, 'sections' => [
                ['kind' => 'student_safe', 'body' => 'SYNTHETIC-CONTENT-STUDENT-SAFE'],
                ['kind' => 'teacher_only', 'body' => 'SYNTHETIC-CONTENT-TEACHER-PRIVATE'],
                ['kind' => 'unknown', 'body' => 'SYNTHETIC-CONTENT-UNCLASSIFIED'],
            ]]]);
        app(SubmitEntry::class)->execute($entry->id, $input['actor']);
    } else {
        $entry = KbEntry::query()->findOrFail($input['id']);

        if ($input['action'] === 'publish') {
            app(PublishEntry::class)->execute($entry->id, $input['actor'],
                ['moderated_by' => $input['actor'], 'moderated_at' => now()->toIso8601String()]);
        } elseif ($input['action'] === 'archive') {
            app(ArchiveEntry::class)->execute($entry->id, $input['actor']);
        } elseif ($input['action'] === 'cleanup') {
            if ($entry->status === KbEntryStatus::Published) {
                app(ArchiveEntry::class)->execute($entry->id, $input['actor']);
            }

            // Accepted publication custody is an immutable audit identity. The marked disposable
            // run DB owns its final removal; never bypass the publication/FK guards in teardown.
            return ['cleaned' => true, 'retained_audit_entry' => $entry->id, 'retained_topic' => $entry->topic_id];
        } elseif ($input['action'] !== 'read') {
            throw new RuntimeException('Unknown Content transcript fixture action.');
        }
    }
    $entry->refresh();
    $basis = KbPublicationBasis::query()->where('entry_id', $entry->id)->where('object_revision', $entry->material_revision)->first();

    return ['id' => $entry->id, 'revision' => $entry->material_revision, 'state' => $entry->status->value,
        'basis' => $basis?->id, 'verdict' => $basis?->verdict_id, 'prescreen' => $basis?->prescreen_id];
});
echo json_encode($value + ['login' => DB::selectOne('SELECT session_user AS login')->login,
    'foreign_identity_loaded' => class_exists('Identity\\Domain\\Models\\User', false)], JSON_THROW_ON_ERROR);
