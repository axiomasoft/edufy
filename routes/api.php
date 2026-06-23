<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\CrisisEventController;
use App\Http\Controllers\Api\V1\ConsentController;
use App\Http\Controllers\Api\V1\ErasureRequestController;
use App\Http\Controllers\Api\V1\KnowledgeMapController;
use App\Http\Controllers\Api\V1\LessonController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\SessionTaskController;
use App\Http\Controllers\Api\V1\StudentController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| Sanctum в проекте не подключён — API ходит под тем же session/web-гардом,
| что и панель (middleware web + auth): сессия и CSRF работают, в тестах
| достаточно actingAs($user). Транспорт авторизации для не-браузерных
| клиентов (мобайл/SPA-токены) — открытый вопрос, см. NIGHTLY_REPORT.md.
|
| Доступ к ресурсам конкретного ученика/сессии дополнительно гейтится внутри
| контроллеров (GuardianGuard / owner-guard): связь родитель↔ученик или
| владение сессией, а не просто факт залогиненности.
|
*/

Route::prefix('v1')
    ->middleware(['web', 'auth'])
    ->group(function (): void {
        // Профиль ученика (US-001): заведение родителем + чтение опекуном/самим учеником
        Route::post('students', [StudentController::class, 'store']);
        Route::get('students/{student}', [StudentController::class, 'show']);

        // Согласия ФЗ-152 (append-only выдача/отзыв + чтение активных)
        Route::get('students/{student}/consents', [ConsentController::class, 'index']);
        Route::post('students/{student}/consents', [ConsentController::class, 'store']);

        // Право на забвение (ФЗ-152 / BRD §7.4): приём запроса опекуна на удаление ПД ученика.
        // Факт пишется в audit_log, каскад стирания уходит в очередь (ExecuteErasureJob).
        Route::post('students/{student}/erasure-requests', [ErasureRequestController::class, 'store'])
            ->name('api.v1.students.erasure-requests.store');

        // Старт ИИ-сессии (consent-gate)
        Route::post('sessions', [SessionController::class, 'store'])->name('api.v1.sessions.store');

        // Чтение состояния/итогов сессии (владелец-ученик либо связанный опекун)
        Route::get('sessions/{session}', [SessionController::class, 'show'])->name('api.v1.sessions.show');

        // История сессий ученика с пагинацией (сам ученик либо опекун)
        Route::get('students/{student}/sessions', [SessionController::class, 'index'])->name('api.v1.students.sessions');

        // Карта знаний ученика (read-only: mastery/error_count/error_patterns) — сам ученик либо опекун
        Route::get('students/{student}/knowledge-map', [KnowledgeMapController::class, 'index'])->name('api.v1.students.knowledge-map');

        // Родительские отчёты (read-only, anti-exfiltration): сводка последней сессии + агрегат за период.
        // Сам ученик либо связанный опекун; строится строго из персистнутых структурных полей сессий.
        Route::get('students/{student}/reports/latest', [ReportController::class, 'latest'])->name('api.v1.students.reports.latest');
        Route::get('students/{student}/reports', [ReportController::class, 'index'])->name('api.v1.students.reports');

        // Завершение ИИ-сессии владельцем (FSM active → completed + отчётный Job)
        Route::post('sessions/{session}/end', [SessionController::class, 'end'])->name('api.v1.sessions.end');

        // Отмена урока родителем-опекуном (FSM scheduled/active → cancelled + lsn_event)
        Route::post('lessons/{lesson}/cancel', [LessonController::class, 'cancel'])
            ->name('api.v1.lessons.cancel');

        // Задачи сессии: создание из текста условия + подтверждение/правка статуса
        Route::post('sessions/{session}/tasks', [SessionTaskController::class, 'store']);
        Route::patch('sessions/{session}/tasks/{task}', [SessionTaskController::class, 'update']);

        // Админ-ревью кризис-событий (F-SAFE-1): очередь непроверенных + вынесение вердикта.
        // Доступ — только супер-админ (AzGuard-роль super-admin), проверяется в контроллере.
        Route::get('admin/crisis-events', [CrisisEventController::class, 'index'])
            ->name('api.v1.admin.crisis-events.index');
        Route::post('admin/crisis-events/{crisisEvent}/review', [CrisisEventController::class, 'review'])
            ->name('api.v1.admin.crisis-events.review');
    });
