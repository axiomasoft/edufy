<?php

declare(strict_types=1);

namespace ContentStudio\Application\Lifecycle;

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Identity\Application\Users\UserRecordWriter;
use Edufy\Kernel\Lifecycle\ErasureHandler as ErasureHandlerContract;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ContentErasureHandler implements ErasureHandlerContract
{
    public function __construct(
        private TenantContext $tenant,
        private UserRecordWriter|false|null $users = null,
    ) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = [
            'scripts_anonymized' => 0,
            'storyboards_anonymized' => 0,
            'qa_reviews_anonymized' => 0,
            'modules_age_rated_anonymized' => 0,
            'style_profiles_anonymized' => 0,
            'manifest_human_refs_anonymized' => 0,
        ];

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.lifecycle.contenterasurehandler.erase');
        $this->tenant->runPlatform(operation: function () use ($subjectUserId, &$counts): void {
            $replacementId = $this->anonymizedActorId();

            $counts['scripts_anonymized'] += CntScript::query()
                ->where('approved_by', $subjectUserId)
                ->update(['approved_by' => $replacementId]);
            $counts['storyboards_anonymized'] += VidStoryboard::query()
                ->where('approved_by', $subjectUserId)
                ->update(['approved_by' => $replacementId]);
            $counts['qa_reviews_anonymized'] += CntQaReview::query()
                ->where('reviewed_by', $subjectUserId)
                ->update(['reviewed_by' => $replacementId]);
            $counts['style_profiles_anonymized'] += CntStyleProfile::query()
                ->where('created_by', $subjectUserId)
                ->update(['created_by' => $replacementId]);

            $counts['modules_age_rated_anonymized'] += CntModule::query()
                ->where('age_rated_by', $subjectUserId)
                ->update(['age_rated_by' => $replacementId]);

            CntModule::query()
                ->whereNotNull('production_manifest')
                ->each(function (CntModule $module) use ($subjectUserId, $replacementId, &$counts): void {
                    $manifest = $module->production_manifest;
                    if (! is_array($manifest)) {
                        return;
                    }
                    $updated = $this->anonymizeManifestHumanRefs(manifest: $manifest, subjectUserId: $subjectUserId, replacementId: $replacementId);
                    if ($updated !== null) {
                        $counts['manifest_human_refs_anonymized'] += $updated;
                        CntModule::query()->whereKey($module->id)->update(['production_manifest' => $manifest]);
                    }
                });
        });

        return new ErasureReport(action: 'anonymize', counts: $counts);
    }

    /** @param array<string, mixed> $manifest */
    private function anonymizeManifestHumanRefs(array &$manifest, string $subjectUserId, string $replacementId): ?int
    {
        if (! isset($manifest['human_contributions']) || ! is_array($manifest['human_contributions'])) {
            return null;
        }

        $changed = 0;
        $contributions = $manifest['human_contributions'];
        foreach ($contributions as $index => $row) {
            if (is_array($row) && ($row['user_id'] ?? null) === $subjectUserId) {
                $row['user_id'] = $replacementId;
                $contributions[$index] = $row;
                $changed++;
            }
        }
        $manifest['human_contributions'] = $contributions;

        return $changed > 0 ? $changed : null;
    }

    private function anonymizedActorId(): string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.lifecycle.contenterasurehandler.anonymizedActorId');
        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->users, \Identity\Application\Users\UserRecordWriter::class)->firstOrCreateByEmail(
            email: 'content-erasure-anonymized@invalid.example',
            name: 'Anonymized content actor',
        );
    }
}
