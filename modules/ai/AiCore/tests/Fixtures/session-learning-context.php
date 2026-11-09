<?php

declare(strict_types=1);

use AiCore\Application\Lessons\SessionLearningContext;
use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Lessons\LessonIntent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require dirname(__DIR__, 5).'/apps/ai/vendor/autoload.php';
ServiceWorker::boot();
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (DB::selectOne('SELECT session_user AS login')->login !== 'ai_runtime') {
    throw new RuntimeException('Learning context worker requires its owning runtime LOGIN.');
}
Event::listen(TransactionBeginning::class, static function () use ($input): void {
    // This is after the actual Identity/School/consent preflight, before waiting for the owning row lock.
    file_put_contents($input['barrier'], 'authorized');
});
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), static function () use ($input): array {
    try {
        $value = app(SessionLearningContext::class)->update($input['session'], $input['credential'], $input['revision'],
            new LearningContext(new LessonIntent('Worker update', 'guide')));

        return ['outcome' => 'updated', 'revision' => $value['revision']];
    } catch (LogicException $failure) {
        return ['outcome' => 'refused', 'reason' => $failure->getMessage()];
    }
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
