<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

/**
 * Runs an effect only after a fresh validate. A credential that was valid earlier is checked again
 * immediately before the effect and is not reused from memory.
 */
final readonly class DeferredEffect
{
    public function __construct(private PrincipalClient $principals) {}

    public function run(string $audience, CallContext $context, callable $effect): mixed
    {
        $call = $this->principals->validate($audience, $context);
        if ($call->denied()) {
            return $call;
        }

        return $effect($call->facts);
    }
}
