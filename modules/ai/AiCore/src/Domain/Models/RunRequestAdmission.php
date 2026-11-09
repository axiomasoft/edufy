<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Immutable binding retained even when Commerce or the HTTP outcome is unknown. */
#[Table(name: 'ai_run_request_admissions')]
final class RunRequestAdmission extends Model {}
