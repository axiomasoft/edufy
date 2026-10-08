<?php
declare(strict_types=1);
require '/app/bootstrap/runtime.php';
$root=__DIR__.'/production-candidate';
mkdir($root);
file_put_contents($root.'/artifact.json',json_encode(['schema_version'=>0,'source_gate_state'=>'quarantined','runtime'=>'learning','allowed_processes'=>['http']]));
putenv('APP_RUNTIME=learning'); putenv('APP_PROCESS=http');
try { edufy_runtime_preflight($root); throw new RuntimeException('Unexpected candidate production acceptance'); }
catch (RuntimeException $error) {
 if ($error->getMessage()!=='Runtime/process does not match the artifact.') throw $error;
 if (count(spl_autoload_functions())!==0) throw new RuntimeException('Unexpected autoload');
 echo json_encode(['status'=>'PASS','message'=>$error->getMessage(),'autoload_count'=>0,'php'=>PHP_VERSION])."\n";
}
