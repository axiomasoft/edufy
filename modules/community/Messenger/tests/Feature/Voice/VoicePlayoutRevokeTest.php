<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature\Voice;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Tests\Support\SyntheticP12MessengerVoiceWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MessengerVoiceWitnesses.php';

final class VoicePlayoutRevokeTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_messenger_barge_in_and_consent_revoke_fence_transcript_projection_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $witness = new SyntheticP12MessengerVoiceWitnesses;
        $this->app->instance(VoiceTranscriptPlayoutPort::class, $witness);
        $this->app->forgetInstance(ProjectVoiceTranscriptPlayout::class);
        $service = $this->app->make(ProjectVoiceTranscriptPlayout::class);

        $schoolId = (string) Str::uuid();
        $service->project($schoolId, 'chan-1', 'sess-1', 'utt-rev-1', 'turn-rev-1', 'Ответ до отзыва согласия');

        $revoked = $service->cutOrRevoke($schoolId, 'chan-1', 'sess-1', 'utt-rev-1', 'consent_revoked', 300, expectedClosureRevision: 0);
        self::assertSame('revoked', $revoked->status);
        self::assertTrue($revoked->revoked);
        self::assertSame('consent_revoked', $revoked->revokeReason);
        self::assertNull($revoked->heardText);
    }
}
