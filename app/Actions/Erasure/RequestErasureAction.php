<?php

declare(strict_types=1);

namespace App\Actions\Erasure;

use App\Actions\Audit\WriteAuditLogAction;
use App\Jobs\Erasure\ExecuteErasureJob;
use App\Models\User\User;
use App\Support\Authorization\ApiError;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Приём запроса родителя на удаление данных ученика (Right-to-Erasure, BRD §7.4).
 *
 * Выделенной модели erasure_request в схеме НЕТ, поэтому «запрос» фиксируется как факт в
 * журнале (audit_log, action='erasure.requested') и запускает асинхронный каскад
 * ExecuteErasureJob. Сам каскад (обезличивание, удаление профиля/связей) — в ExecuteErasureAction.
 *
 * Rate-limit 1/сутки/ученика: повторный запрос на того же ученика в пределах суток — это почти
 * всегда дубль (двойной тап, ретрай), а не намерение; second-request → 429. Защита от случайного
 * многократного запуска необратимого каскада, а не от злоупотребления.
 *
 * Транзакция здесь не нужна: audit-запись и постановка Job в очередь — разные подсистемы,
 * объединять их в одну БД-транзакцию нечего. Аудит пишется ПЕРЕД диспатчем, чтобы факт приёма
 * остался в журнале, даже если очередь временно недоступна.
 */
final readonly class RequestErasureAction
{
    private const RATE_LIMIT_WINDOW_SEC = 86_400;

    public function __construct(
        private WriteAuditLogAction $writeAuditLog,
    ) {}

    public function execute(User $parent, string $studentId, ?string $ip): void
    {
        $this->ensureWithinRateLimit(studentId: $studentId);

        $this->writeAuditLog->handle(
            actorId: (string) $parent->getKey(),
            action: 'erasure.requested',
            objectType: 'user',
            objectId: $studentId,
            payload: ['scope' => 'postgres'],
            ip: $ip,
        );

        ExecuteErasureJob::dispatch($studentId);
    }

    /**
     * Бросает 429 ERASURE_RATE_LIMITED, если по этому ученику уже был запрос в течение суток.
     * Ключ — по student_id (а не по родителю), чтобы дубли от разных опекунов тоже схлопывались.
     */
    private function ensureWithinRateLimit(string $studentId): void
    {
        $key = "erasure-request:{$studentId}";

        if (RateLimiter::tooManyAttempts(key: $key, maxAttempts: 1)) {
            throw new ApiError(
                statusCode: 429,
                errorCode: 'ERASURE_RATE_LIMITED',
                message: 'Запрос на удаление данных этого ученика уже принят. Повторить можно через сутки.',
            );
        }

        RateLimiter::hit(key: $key, decaySeconds: self::RATE_LIMIT_WINDOW_SEC);
    }
}
