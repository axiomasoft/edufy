<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
switch ($input['action']) {
    case 'parents':
        ParentLink::query()->where('student_id', $input['student'])->whereNotIn('parent_id', $input['parents'])->delete();
        foreach ($input['parents'] as $parent) {
            ParentLink::query()->firstOrCreate(['student_id' => $input['student'], 'parent_id' => $parent], ['relation' => 'parent', 'consent_given' => false, 'is_primary' => true]);
        }
        echo json_encode(['linked' => count($input['parents'])], JSON_THROW_ON_ERROR);
        break;
    case 'revoke':
        $updated = User::query()->whereKey($input['parent'])->update(['blocked_at' => $input['blocked'] ? now() : null]);
        echo json_encode(['updated' => $updated], JSON_THROW_ON_ERROR);
        break;
    default:
        throw new RuntimeException('Unknown Identity fixture action.');
}
