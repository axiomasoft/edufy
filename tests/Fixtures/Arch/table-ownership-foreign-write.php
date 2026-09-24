<?php

declare(strict_types=1);

namespace Journal\Fixtures;

use Illuminate\Support\Facades\DB;

final class ForeignWrite
{
    public function foreignWrite(): void
    {
        DB::table('idt_student_transfers')->insert([]);
    }
}
