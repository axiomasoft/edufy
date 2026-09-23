<?php

declare(strict_types=1);

namespace ContentStudio\Application\Lifecycle;

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Platform\Contracts\ErasureHandler as ErasureHandlerContract;
use Platform\Contracts\ErasureReport;
use Platform\Contracts\TenantContext;

final readonly class ErasureHandler implements ErasureHandlerContract
{
    public function __construct(private TenantContext $tenant) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = [
            'pretraining_deleted' => 0,
            'entries_anonymized' => 0,
            'sources_anonymized' => 0,
        ];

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
        /** @var User $user */
        $user = User::query()->firstOrCreate(
            attributes: ['email' => 'kb-erasure-anonymized@invalid.example'],
            values: ['name' => 'Anonymized KB actor', 'password' => Hash::make(Str::random(64))],
        );

        return $user->id;
    }
}
