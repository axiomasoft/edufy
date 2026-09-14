<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('provides the canonical agreed date and resolution note on the transfer coordinator', function (): void {
    expect(Schema::hasColumns(table: 'idt_student_transfers', columns: ['agreed_exit_date', 'resolution_note', 'exit_order_id']))->toBeTrue();
});
