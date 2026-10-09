<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Files\HasAttachment;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\AbsenceEpisode;

final readonly class AbsenceProofGate
{
    public function __construct(
        private AttachFile $attachFile,
        private HasAttachment $attachments,
        private SettingsPort $settings,
    ) {}

    public function link(AbsenceEpisode $episode, ?string $fileId): void
    {
        $required = $this->settings->resolve(
            key: 'jrn.excused_absence_requires_proof',
            scopeIds: ['school' => $episode->school_id],
        ) === true;

        if ($fileId === null && $required) {
            throw new JournalException('Для эпизода отсутствия требуется прикреплённая справка.');
        }

        if ($fileId === null) {
            return;
        }

        $this->attachFile->attach(
            fileId: $fileId,
            attachableType: AbsenceEpisode::class,
            attachableId: $episode->id,
        );

        if (! $this->attachments->hasAttachment(attachableType: AbsenceEpisode::class, attachableId: $episode->id)) {
            throw new JournalException('Справка не была привязана к эпизоду отсутствия.');
        }
    }
}
