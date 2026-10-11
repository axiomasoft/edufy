<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv94 transfer code does not mutate historical foreign-domain carriers', function (): void {
    $source = File::get(dirname(base_path(), 2).'/modules/school/Contingent/src/Application/Transfer/TransferProcessHandler.php');

    expect($source)->not->toMatch('/(?:jrn_|idt_consents|soc_)/')
        ->and($source)->toContain('closeSchoolEpisode')
        ->and($source)->toContain('openSchoolEpisode');
});
