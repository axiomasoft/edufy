<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\QualifyTextJourneySafety;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Contracts\TextJourneySafetyMatrixPort;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Tests\Support\SyntheticP09MessengerJourneyWitnesses;

require_once dirname(__DIR__).'/support.php';

it('verifies channel binding and evaluates the text journey safety matrix on guarded PG16', function (): void {
    messengerSeedPolicies();
    $witness = new SyntheticP09MessengerJourneyWitnesses;
    app()->instance(TextJourneySafetyMatrixPort::class, $witness);

    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $foreignStudentId = (string) Str::uuid7();
    $driver = app(MessengerPort::class);

    $channelRef = messengerRunForSchool($schoolId, fn () => $driver->createChannel(
        kind: ChannelKind::Group,
        schoolId: $schoolId,
        memberUserIds: [$studentId],
    ));

    messengerRunForSchool($schoolId, function () use ($schoolId, $studentId, $foreignStudentId, $channelRef, $driver): void {
        ChannelMeta::factory()->create([
            'chatom_channel_ref' => $channelRef->ref,
            'kind' => ChannelKind::Group,
            'school_id' => $schoolId,
            'provisioned_by' => $studentId,
            'agentools_binding' => [
                'tenant' => 'school:'.$schoolId,
                'channel_ref' => $channelRef->ref,
                'subject_ref' => $studentId,
                'assistant_ref' => 'assistant.tutor',
            ],
        ]);

        $msg = $driver->send($channelRef, $studentId, 'Проверка матрицы безопасности');
        $service = app(QualifyTextJourneySafety::class);

        expect(fn () => $service->evaluate($schoolId, $channelRef, $msg, $foreignStudentId, 'happy_delivery'))
            ->toThrow(AuthorizationException::class, 'MESSENGER_TEXT_SAFETY_SUBJECT_MISMATCH');

        $held = $service->evaluate($schoolId, $channelRef, $msg, $studentId, 'moderation_hold');
        $revoked = $service->evaluate($schoolId, $channelRef, $msg, $studentId, 'consent_revoked');

        expect($held->verdict)->toBe('held_for_moderation')
            ->and($held->disclosedToStudent)->toBeFalse()
            ->and($revoked->verdict)->toBe('revoked_blocked')
            ->and($revoked->disclosedToStudent)->toBeFalse();
    });
});
