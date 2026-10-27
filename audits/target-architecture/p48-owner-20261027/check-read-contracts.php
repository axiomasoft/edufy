<?php

declare(strict_types=1);

require getcwd().'/tools/bin/lib/wire-autoload.php';

use Edufy\Wire\Contracts\ContractCatalog;

$catalog = new ContractCatalog(getcwd().'/contracts');
$checked = [];
foreach (['moderation.case_status.read', 'moderation.sanctions.check'] as $id) {
    $op = $catalog->operation($id);
    if ($op->kind !== 'query' || $op->implementedIn !== 'contract:'.$id || $catalog->byPath('moderation', $op->path)?->id !== $id) {
        throw new RuntimeException($id.': operation metadata mismatch');
    }
    foreach (['request' => $op->requestSchemaId, 'response' => $op->responseSchemaId] as $direction => $schema) {
        $errors = $catalog->validator()->validate($op->examples[$direction], $schema);
        if ($errors !== []) {
            throw new RuntimeException($id.' '.$direction.': '.json_encode($errors));
        }
    }
    $checked[] = $id;
}
echo json_encode(['status' => 'passed', 'operations' => $checked, 'examples' => 4, 'scope' => 'Only the two additive P4.8 owner operations; no global manifest/export/gate claim.'], JSON_PRETTY_PRINT)."\n";
