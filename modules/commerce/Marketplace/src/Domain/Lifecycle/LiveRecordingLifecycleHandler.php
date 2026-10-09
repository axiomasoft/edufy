<?php

declare(strict_types=1);

namespace Marketplace\Domain\Lifecycle;

use Carbon\CarbonImmutable;
use Marketplace\Domain\Live\Services\RecordingRetentionHandler;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Infrastructure\Lifecycle\LiveSessionStudentSubjectResolver;
use Marketplace\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final class LiveRecordingLifecycleHandler
{
    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        RecordingRetentionHandler::register(registry: $registry);

        $registry->registerErasure(
            contour: 'mkt_live_sessions',
            handler: LiveSessionErasureHandler::class,
            models: [MktLiveSession::class],
            retentionBasis: 'P0.13 pending: a sole-student recording is purged on erasure; the session row and destruction act stay. A recording shared with another paid student is retained.',
        );
    }
}

final readonly class LiveSessionErasureHandler implements ErasureHandler
{
    public function __construct(
        private RecordingRetentionHandler|false|null $recordings = null,
        private LiveSessionStudentSubjectResolver|false|null $subjects = null,
    ) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.lifecycle.livesessionerasurehandler.erase');
        $listingIds = MktPurchase::query()
            ->where('student_id', $subjectUserId)
            ->pluck('listing_id')
            ->unique()
            ->all();

        $purged = 0;
        $retainedShared = 0;
        foreach (MktLiveSession::query()->whereIn('listing_id', $listingIds)->orderBy('id')->lazyById(50) as $session) {
            /** @var MktLiveSession $session */
            $subjectIds = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->subjects, \Marketplace\Infrastructure\Lifecycle\LiveSessionStudentSubjectResolver::class)->subjectUserIds(model: $session);
            if (! in_array($subjectUserId, $subjectIds, true)) {
                continue;
            }

            $others = [];
            foreach ($subjectIds as $id) {
                if ($id !== $subjectUserId) {
                    $others[] = $id;
                }
            }
            if ($others !== []) {
                $retainedShared++;

                continue;
            }

            if ($session->recording_file_id !== null && $session->recording_file_id !== '') {
                \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->recordings, \Marketplace\Domain\Live\Services\RecordingRetentionHandler::class)->purgeSessionRecording(session: $session, at: CarbonImmutable::now('UTC'));
                $purged++;
            }
        }

        return new ErasureReport(action: 'tombstone', counts: [
            'live_recordings_purged' => $purged,
            'live_sessions_retained_shared' => $retainedShared,
        ]);
    }
}
