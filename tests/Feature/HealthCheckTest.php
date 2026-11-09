<?php

declare(strict_types=1);

it('отвечает 200 на /up', function (): void {
    $this->get('/up')->assertOk();
});
