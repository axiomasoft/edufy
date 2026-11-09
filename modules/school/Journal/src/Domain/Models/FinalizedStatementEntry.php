<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $school_id
 * @property string $statement_id
 * @property string $student_id
 * @property string $class_subject_id
 * @property string $captured_mark_id
 * @property string|null $mark_id
 * @property string $value
 * @property string $scale_id
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_finalized_statement_entries')]
final class FinalizedStatementEntry extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}
