<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Application\Erasure\DetectOverdueRequests;
use Platform\Application\Erasure\RunErasure;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Models\ErasureRequest;

final class RunErasureCommand extends Command
{
    protected $signature = 'erasure:run {--limit=50 : Maximum requests per invocation}';

    protected $description = 'Execute explicitly submitted erasure requests; report overdue requests.';

    public function handle(RunErasure|false|null $run = null, DataLifecycleRegistry|false|null $registry = null, DetectOverdueRequests|false|null $overdue = null): int
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.console.runerasurecommand');
        $run = \Platform\Infrastructure\Composition\OwnerAdmission::resolve($run, \Platform\Application\Erasure\RunErasure::class);
        $registry = \Platform\Infrastructure\Composition\OwnerAdmission::resolve($registry, \Platform\Contracts\DataLifecycleRegistry::class);
        $overdue = \Platform\Infrastructure\Composition\OwnerAdmission::resolve($overdue, \Platform\Application\Erasure\DetectOverdueRequests::class);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('Limit must be between 1 and 1000.');

            return self::FAILURE;
        }
        $remaining = $limit;
        $failed = false;
        $deadline = microtime(true) + 120;
        $registry->forEachContext(operation: function () use ($run, $overdue, &$remaining, &$failed, $deadline): void {
            foreach ($overdue->execute() as $id) {
                $this->warn('Overdue erasure request: '.$id);
            }
            /** @var ErasureRequest $request */
            foreach (ErasureRequest::query()->whereIn('status', ['received', 'in_progress'])->lazyById(chunkSize: 50) as $request) {
                if ($remaining <= 0 || microtime(true) >= $deadline) {
                    break;
                }
                $remaining--;
                try {
                    $run->execute(requestId: $request->id, deadline: $deadline);
                } catch (\Throwable $exception) {
                    $this->error('Erasure request '.$request->id.' failed: '.$exception->getMessage());
                    $failed = true;
                }
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
