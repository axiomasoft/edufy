<?php

declare(strict_types=1);

namespace ContentStudio\Application\Lifecycle;

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Identity\Application\Users\UserRecordWriter;
use Edufy\Kernel\Lifecycle\ErasureHandler as ErasureHandlerContract;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ErasureHandler implements ErasureHandlerContract
{
    public function __construct(
        private TenantContext $tenant,
        private UserRecordWriter|false|null $users = null,
    ) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = [
            'pretraining_deleted' => 0,
            'entries_anonymized' => 0,
            'sources_anonymized' => 0,
        ];

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.lifecycle.erasurehandler.erase');
        $this->tenant->runPlatform(operation: function () use ($subjectUserId, &$counts): void {
            $deleted = KbPretrainingCompletion::query()
                ->where('student_id', $subjectUserId)
                ->delete();
            $counts['pretraining_deleted'] += is_int($deleted) ? $deleted : 0;

            $replacementId = $this->anonymizedActorId();

            $counts['entries_anonymized'] += KbEntry::query()
                ->where('created_by', $subjectUserId)
                ->update(['created_by' => $replacementId]);
            $counts['entries_anonymized'] += KbEntry::query()
                ->where('moderated_by', $subjectUserId)
                ->update(['moderated_by' => $replacementId]);

            $counts['sources_anonymized'] += KbSource::query()
                ->where('created_by', $subjectUserId)
                ->update(['created_by' => $replacementId]);
        });

        return new ErasureReport(action: 'anonymize', counts: $counts);
    }

    private function anonymizedActorId(): string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.lifecycle.erasurehandler.anonymizedActorId');
        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->users, \Identity\Application\Users\UserRecordWriter::class)->firstOrCreateByEmail(
            email: 'kb-erasure-anonymized@invalid.example',
            name: 'Anonymized KB actor',
        );
    }
}
