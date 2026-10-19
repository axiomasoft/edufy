<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

interface TtsAdapter
{
    public function descriptor(): ProviderDescriptor;

    public function generate(GenerationRequest $request): GenerationResult;
}
