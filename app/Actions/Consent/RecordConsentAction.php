<?php

declare(strict_types=1);

namespace App\Actions\Consent;

use App\Actions\Audit\WriteAuditLogAction;
use App\Enums\Identity\ConsentType;
use App\Models\Identity\Consent;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Фиксирует выдачу или отзыв согласия. Ключевой инвариант ФЗ-152: история неизменяема —
 * каждое действие это НОВАЯ строка idt_consents (granted=true|false), существующие строки
 * не трогаем. Источник истины — именно эта таблица; ParentLink.consent_given держим как
 * денорм-кеш и подтягиваем к актуальному состоянию pd_processing.
 *
 * Всё в одной транзакции: либо появились и согласие, и ровно одна запись аудита (и кеш
 * синхронизирован), либо ничего — журнал не должен расходиться с фактом.
 */
final readonly class RecordConsentAction
{
    public function __construct(
        private WriteAuditLogAction $writeAuditLog,
    ) {}

    public function handle(
        User $parent,
        string $studentId,
        ConsentType $type,
        bool $granted,
        string $policyVersion,
        ?string $ip,
        ?string $userAgent,
    ): Consent {
        return DB::transaction(function () use (
            $parent, $studentId, $type, $granted, $policyVersion, $ip, $userAgent,
        ): Consent {
            $now = Carbon::now();

            $consent = Consent::create([
                'parent_id' => $parent->getKey(),
                'student_id' => $studentId,
                'type' => $type,
                'policy_version' => $policyVersion,
                'granted' => $granted,
                'granted_at' => $now,
                'revoked_at' => $granted ? null : $now,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'evidence_hash' => $this->evidenceHash($policyVersion),
            ]);

            // Денорм-кеш consent_given отражает только базовое согласие на обработку ПД —
            // без него ИИ-сессии не стартуют. Прочие типы (голос/камера/маркетинг) живут
            // лишь в idt_consents и здесь намеренно не задевают кеш.
            if ($type === ConsentType::PdProcessing) {
                ParentLink::query()
                    ->where('parent_id', $parent->getKey())
                    ->where('student_id', $studentId)
                    ->update([
                        'consent_given' => $granted,
                        'consent_at' => $now,
                        'consent_ip' => $ip,
                    ]);
            }

            $this->writeAuditLog->handle(
                actorId: (string) $parent->getKey(),
                action: $granted ? 'consent.granted' : 'consent.revoked',
                objectType: 'consent',
                objectId: (string) $consent->getKey(),
                // Только обезличенные метаданные — никакого сырого ПД в журнале.
                payload: [
                    'type' => $type->value,
                    'policy_version' => $policyVersion,
                    'granted' => $granted,
                ],
                ip: $ip,
            );

            return $consent;
        });
    }

    /**
     * Доказательство того, под какой редакцией политики родитель поставил подпись:
     * SHA256 текста формы из конфига, а при его отсутствии — самой версии.
     */
    private function evidenceHash(string $policyVersion): string
    {
        $policyText = config('edufy.consent.policy_text');

        return hash('sha256', is_string($policyText) ? $policyText : $policyVersion);
    }
}
