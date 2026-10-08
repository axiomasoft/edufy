<?php
require __DIR__.'/probe.php';

$callbackResults = [];
foreach ([Showcase\Contracts\ShowcaseWriter::class => Showcase\Application\ShowcaseWriter::class, Showcase\Contracts\EnrollmentFunnelReader::class => Showcase\Infrastructure\EnrollmentFunnelEloquentReader::class] as $abstract => $concrete) {
    $binding = $app->getBindings()[$abstract];
    $captured = (new ReflectionFunction($binding['concrete']))->getStaticVariables();
    $check(($captured['abstract'] ?? null) === $abstract && ($captured['concrete'] ?? null) === $concrete && $binding['shared'] === false, 'actual lazy bind target '.$abstract);
}
$check($retention->guards() === ['active_complaint', 'active_sanction', 'legal_hold', 'journal_attachment'], 'exact pure retention guards retained');
$policy = new Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy;
$check($policy->submit(null, []) === true && $policy->submit('student', ['student_user_id' => 'student']) === true && $policy->submit('actor', []) === true, 'pure submit fast paths preserved');
foreach (['submit' => ['parent', ['student_user_id' => 'student']], 'staff' => ['actor', ['school_id' => 'school']], 'cancel' => ['actor', ['school_id' => 'school', 'student_user_id' => 'student']]] as $method => $arguments) {
    try { $policy->$method(...$arguments); $check(false, 'policy '.$method.' must be unavailable'); }
    catch (App\Runtime\CapabilityUnavailable $error) { $expectUnavailable($error, 'public.showcase.enrollment_authorization'); }
}
$expectedTopology = [
 ['enrollment.take_in_review', ['new'], 'contacted'],
 ['enrollment.supplement_child_grade', ['contacted'], 'contacted'],
 ['enrollment.approve', ['contacted'], 'approved'],
 ['enrollment.reject', ['new', 'contacted'], 'rejected'],
 ['enrollment.cancel', ['new', 'contacted', 'approved'], 'cancelled'],
 ['enrollment.request', '[*]', 'new'], ['enrollment.register', '[*]', 'new'],
];
$collaboratorAttempts = 0;
$app->beforeResolving(Showcase\Domain\Fsm\Guards\EnrollmentRequestGuard::class, static function () use (&$collaboratorAttempts): never { $collaboratorAttempts++; throw new LogicException('FSM_COLLABORATOR_BEFORE_ADMISSION'); });
foreach (['make' => fn () => $app->make(Showcase\Domain\Fsm\EnrollmentRequestMachine::class), 'build' => fn () => $app->build(Showcase\Domain\Fsm\EnrollmentRequestMachine::class), 'new' => fn () => new Showcase\Domain\Fsm\EnrollmentRequestMachine] as $mode => $factory) {
    $machine = $factory();
    $edges = array_merge($machine->transitions(), [$machine->requestCreation(), $machine->registerCreation()]);
    $check(array_map(fn ($edge) => [$edge->name, $edge->from, $edge->to], $edges) === $expectedTopology, 'exact original topology '.$mode);
    foreach ($edges as $edge) {
        foreach (['guard', 'policy', 'action'] as $callback) {
            $isCreation = $edge instanceof Platform\Contracts\NamedCreationTransition;
            $args = match ($callback) { 'guard' => $isCreation ? [[]] : [[], []], 'policy' => ['actor', []], 'action' => $isCreation ? [[], 'actor'] : [[], []] };
            try {
                ($edge->$callback)(...$args);
                $callbackResults[] = ['mode' => $mode, 'edge' => $edge->name, 'callback' => $callback, 'result' => 'MISSING_UNAVAILABLE'];
            } catch (App\Runtime\CapabilityUnavailable $error) {
                $expectUnavailable($error, 'public.showcase.state_machine_execution');
                $callbackResults[] = ['mode' => $mode, 'edge' => $edge->name, 'callback' => $callback, 'result' => 'exact_unavailable'];
            } catch (Throwable $error) {
                $callbackResults[] = ['mode' => $mode, 'edge' => $edge->name, 'callback' => $callback, 'result' => get_class($error), 'message' => $error->getMessage()];
            }
        }
    }
}
file_put_contents(__DIR__.'/callback-review-'.$role.'.json', json_encode(['php'=>PHP_VERSION, 'callback_results'=>$callbackResults, 'collaborator_attempts'=>$collaboratorAttempts, 'controller_attempts'=>$controllerAttempts], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
$check($collaboratorAttempts === 0 && count(array_filter($callbackResults, fn ($result) => $result['result'] !== 'exact_unavailable')) === 0, 'all callbacks admit before collaborator resolution');
