<?php

use App\Exceptions\Lesson\LessonTransitionNotAllowedException;
use App\Exceptions\Session\ConsentRequiredException;
use App\Exceptions\Session\DisciplineNotResolvedException;
use App\Exceptions\Session\SessionAlreadyActiveException;
use App\Exceptions\Session\SessionAlreadyCompletedException;
use App\Support\Authorization\ApiError;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Доменные ошибки API отдаём единым конвертом {error:{code,message}} —
        // фронт различает причину по стабильному коду, а не по тексту сообщения.
        $exceptions->render(
            fn (ApiError $e, Request $request): JsonResponse => response()->json([
                'error' => [
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                ],
            ], $e->getStatusCode()),
        );

        // Доменные ошибки старта сессии — отдельная иерархия исключений с errorCode()
        // (CONSENT_REQUIRED / SESSION_ALREADY_ACTIVE / DISCIPLINE_NOT_RESOLVED): фронт по коду
        // решает, показать ли экран согласия или предложить закрыть прошлую сессию.
        $exceptions->render(function (ConsentRequiredException|SessionAlreadyActiveException|DisciplineNotResolvedException|SessionAlreadyCompletedException $e): JsonResponse {
            return new JsonResponse(
                data: ['error' => ['code' => $e->errorCode(), 'message' => $e->getMessage()]],
                status: $e->getStatusCode(),
            );
        });

        // Недопустимый переход по графу жизненного цикла урока (LessonStatus) → 422 с кодом
        // LESSON_TRANSITION_NOT_ALLOWED: фронт понимает, что урок в неподходящем статусе.
        $exceptions->render(function (LessonTransitionNotAllowedException $e): JsonResponse {
            return new JsonResponse(
                data: ['error' => ['code' => $e->errorCode(), 'message' => $e->getMessage()]],
                status: $e->getStatusCode(),
            );
        });
    })->create();
