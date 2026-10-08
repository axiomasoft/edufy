<?php
require __DIR__.'/probe.php';
$extra = [];
$resolve = new ReflectionMethod(Illuminate\Container\Container::class, 'resolve');
foreach ($surfaces as $class => [$operation,$methods]) {
    $before = $effects;
    $built = $app->build($class);
    if ($effects !== $before || $constructorWitnesses !== []) { throw new RuntimeException('Build eager dependency'); }
    $extra[] = ['build' => $class, 'pure' => true];
    if ($class !== Identity\Application\Consents\AppendOnlyConsentService::class) {
        $cap = $capabilities[$operation];
        $unavailable('final-review.resolve-noevents.'.$class, fn () => $resolve->invoke($app, $class, [], false), $operation, $cap['owner'], $cap['reason']);
        $extra[] = ['raiseEvents_false' => $class, 'early_admission' => true];
    }
    foreach ((new ReflectionMethod($class,'__construct'))->getParameters() as $p) {
        if (! $p->getType() instanceof ReflectionUnionType || ! $p->isDefaultValueAvailable() || $p->getDefaultValue() !== null) { throw new RuntimeException('Unsafe constructor default'); }
    }
}
// Repeat active read boundary with the actual interface factory while AuditPort is bound to throw.
$reads = ['current' => ['subject','type',Identity\Contracts\ConsentScope::Platform,null], 'currentScoped' => ['subject','type','class','class-id'], 'isGranted' => ['subject','type',null]];
$local = 0;
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($local) implements Illuminate\Database\ConnectionResolverInterface {
    public function __construct(private int &$local) {}
    public function connection($name=null) { $this->local++; throw new LogicException('review-local-boundary'); }
    public function getDefaultConnection(){return 'forbidden';}
    public function setDefaultConnection($name){throw new LogicException('forbidden');}
});
foreach ($reads as $method => $args) {
    $before=$effects; $count=$local;
    try { $tenant->runPlatform(fn () => $app->make(Identity\Contracts\ConsentService::class)->$method(...$args)); throw new RuntimeException('Read missing local boundary'); }
    catch (LogicException $e) { if ($e->getMessage() !== 'review-local-boundary' || $effects !== $before || $local !== $count+1 || $constructorWitnesses !== []) { throw new RuntimeException('Read eager port or wrong boundary'); } }
    $extra[]=['interface_consent_read'=>$method,'local_boundary'=>true,'audit_untouched'=>true];
}
file_put_contents(__DIR__.'/challenge.json', json_encode(['status'=>'PASS','checks'=>count($extra),'local_boundaries'=>$local,'effects'=>$effects,'constructor_witnesses'=>$constructorWitnesses,'results'=>$extra], JSON_PRETTY_PRINT)."\n");
echo json_encode(['independent_challenge'=>'PASS','checks'=>count($extra)])."\n";
