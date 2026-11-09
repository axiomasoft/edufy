<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$student = User::query()->findOrFail($input['student']);
$student->forceFill(['birth_date' => $input['birth_date']])->save();
ParentLink::query()->where('student_id', $student->id)->delete();
if ($input['parent'] !== null) {
    ParentLink::factory()->create(['student_id' => $student->id, 'parent_id' => $input['parent']]);
}
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
