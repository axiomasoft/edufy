<?php

declare(strict_types=1);

namespace Journal\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class OwnerForeignKey
{
    public function ownerForeignKey(): void
    {
        Schema::table('jrn_marks', function (Blueprint $table): void {
            $table->foreignUuid('student_transfer_id')
                ->references('id')
                ->on('idt_student_transfers');
        });
    }
}
