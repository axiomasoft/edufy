<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface ConsentWriteAuthorizer
{
    public function authorize(ConsentRequest $request): void;
}
