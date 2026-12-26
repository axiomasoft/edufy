<?php

declare(strict_types=1);

namespace ContentStudio\Application\Lifecycle;

use ContentStudio\Application\Ports\Identity\AnonymizedActors;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Edufy\Kernel\Lifecycle\ErasureHandler as ErasureHandlerContract;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ErasureHandler implements ErasureHandlerContract
{
    public function __construct(
        private TenantContext $tenant,
        private AnonymizedActors|false|null $users = null,
    ) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = [
            'pretraining_deleted' => 0,
            'entries_anonymized' => 0,
            'sources_anonymized' => 0,
        ];

        RuntimeOwnerAdmission::requireFor('content.application.lifecycle.erasurehandler.erase', 'content');
        $this->tenant->runFor(TenantKey::platform(), operation: function () use ($subjectUserId, &$counts): void {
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
        RuntimeOwnerAdmission::requireFor('content.application.lifecycle.erasurehandler.anonymizedActorId', 'content');

        return RuntimeOwnerAdmission::resolveCollaborator($this->users, AnonymizedActors::class)->firstOrCreateByEmail(
            email: 'kb-erasure-anonymized@invalid.example',
            name: 'Anonymized KB actor',
        );
    }
}
