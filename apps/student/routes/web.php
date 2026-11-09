<?php

declare(strict_types=1);

use App\Auth\AuthController;
use App\Auth\AuthResponses;
use App\Workspace\AssistedProcessController;
use App\Workspace\StudentAssistedProcessRelayPort;
use App\Workspace\StudentTextJourneyRelayPort;
use App\Workspace\StudentVoiceContinuityRelayPort;
use App\Workspace\StudentWorkspaceRelayPort;
use App\Workspace\TextJourneyController;
use App\Workspace\UnavailableStudentAssistedProcessRelay;
use App\Workspace\UnavailableStudentTextJourneyRelay;
use App\Workspace\UnavailableStudentVoiceContinuityRelay;
use App\Workspace\UnavailableStudentWorkspaceRelay;
use App\Workspace\VoiceContinuityController;
use App\Workspace\WorkspaceController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

require_once dirname(__DIR__).'/app/Workspace/bootstrap.php';

if (! app()->bound(StudentWorkspaceRelayPort::class)) {
    app()->singleton(StudentWorkspaceRelayPort::class, UnavailableStudentWorkspaceRelay::class);
}
if (! app()->bound(StudentTextJourneyRelayPort::class)) {
    app()->singleton(StudentTextJourneyRelayPort::class, UnavailableStudentTextJourneyRelay::class);
}
if (! app()->bound(StudentVoiceContinuityRelayPort::class)) {
    app()->singleton(StudentVoiceContinuityRelayPort::class, UnavailableStudentVoiceContinuityRelay::class);
}
if (! app()->bound(StudentAssistedProcessRelayPort::class)) {
    app()->singleton(StudentAssistedProcessRelayPort::class, UnavailableStudentAssistedProcessRelay::class);
}

Route::middleware(AuthResponses::class)->group(function (): void {
    Route::get('/', static fn () => view('student::auth'));
    Route::get('/workspace', static fn () => view('student::workspace'));
    // Deliberately no Laravel CSRF substitution: Identity checks its own token, also in test environments.
    Route::middleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])->group(function (): void {
        Route::get('/identity/csrf', [AuthController::class, 'csrf']);
        Route::post('/identity/login', [AuthController::class, 'login']);
        Route::get('/identity/session', [AuthController::class, 'session']);
        Route::post('/identity/logout', [AuthController::class, 'logout']);
        Route::post('/student-api/v1/auth/{audience}/exchange', [AuthController::class, 'exchange'])
            ->whereIn('audience', ['community', 'ai']);
        Route::get('/student-api/v1/auth/{audience}', [AuthController::class, 'current'])
            ->whereIn('audience', ['community', 'ai']);

        // I26 Student BFF workspace and session continuation surface over audience-bound 'ai' proof.
        Route::get('/student-api/v1/context', [WorkspaceController::class, 'context']);
        Route::get('/student-api/v1/learning-sessions', [WorkspaceController::class, 'discover']);
        Route::post('/student-api/v1/learning-sessions', [WorkspaceController::class, 'start']);
        Route::get('/student-api/v1/learning-sessions/{sessionId}', [WorkspaceController::class, 'show']);
        Route::match(['POST', 'PATCH'], '/student-api/v1/learning-sessions/{sessionId}/context', [WorkspaceController::class, 'updateContext']);
        Route::match(['GET', 'POST'], '/student-api/v1/learning-sessions/{sessionId}/reconcile', [WorkspaceController::class, 'reconcileSession']);
        Route::get('/student-api/v1/operations/{operationId}', [WorkspaceController::class, 'reconcileOperation']);
        Route::post('/student-api/v1/learning-sessions/{sessionId}/continue', [WorkspaceController::class, 'continueSession']);
        Route::post('/student-api/v1/learning-sessions/{sessionId}/handoff', [WorkspaceController::class, 'requestHandoff']);
        Route::get('/student-api/v1/learning-sessions/{sessionId}/handoff/{operationId}', [WorkspaceController::class, 'handoffStatus']);

        // I32/I33 Student BFF end-to-end text learning journey turns, history, status, and runtime continuation.
        Route::post('/student-api/v1/learning-sessions/{sessionId}/turns', [TextJourneyController::class, 'submitTurn']);
        Route::get('/student-api/v1/learning-sessions/{sessionId}/turns', [TextJourneyController::class, 'history']);
        Route::get('/student-api/v1/learning-sessions/{sessionId}/turns/{operationId}', [TextJourneyController::class, 'turnStatus']);
        Route::post('/student-api/v1/learning-sessions/{sessionId}/runtime-continue', [TextJourneyController::class, 'continueRuntime']);

        // I42 Student BFF live voice continuity, playout/interrupt testimony, revoke, and conservative transcript projection.
        Route::post('/student-api/v1/learning-sessions/{sessionId}/voice/utterances', [VoiceContinuityController::class, 'submitUtterance']);
        Route::post('/student-api/v1/learning-sessions/{sessionId}/voice/playout', [VoiceContinuityController::class, 'reportPlayout']);
        Route::post('/student-api/v1/learning-sessions/{sessionId}/voice/revoke', [VoiceContinuityController::class, 'revokeVoice']);
        Route::get('/student-api/v1/learning-sessions/{sessionId}/voice/transcript', [VoiceContinuityController::class, 'readProjection']);

        // I34/I45 Student BFF package-assisted parent and school process proposals, explanations, and confirmed actions.
        Route::get('/student-api/v1/assisted-processes/{processId}', [AssistedProcessController::class, 'showView']);
        Route::post('/student-api/v1/assisted-processes/{processId}/actions', [AssistedProcessController::class, 'confirmAction']);
        Route::get('/student-api/v1/assisted-processes/{processId}/actions/{operationId}', [AssistedProcessController::class, 'reconcileAction']);
    });
});
