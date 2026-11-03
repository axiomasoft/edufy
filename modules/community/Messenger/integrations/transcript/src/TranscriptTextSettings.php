<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenToolsPlatform\Chatom\OwnerReferenceProducer;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Context\ContextTarget;
use AgenToolsPlatform\Core\Models\Deployment;
use AgenToolsPlatform\Core\Models\ModelTransport;
use Closure;
use Edufy\Wire\Client\WireClient;
use InvalidArgumentException;
use PDO;

/** Trusted code binding only. No defaults, credentials in a queue payload, class names or client-selected options. */
final readonly class TranscriptTextSettings
{
    /** @param Closure(Ref):string $keyProvider */
    public function __construct(public PDO $pdo, public string $schema, public string $payloadRoot,
        public Ref $keyRef, public Closure $keyProvider, public ModelTransport $model, public WireClient $commerce,
        public Deployment $deployment, public Ref $credential, public ContextTarget $target,
        public int $priceMinor, public int $leaseSeconds, public int $retentionSeconds,
        public string $profileVersion, public string $policy, public string $system, public bool $citeInputSource = false,
        public ?OwnerReferenceProducer $ownerReferences = null)
    {
        if ($retentionSeconds !== 86400 || $priceMinor < 1 || $leaseSeconds < 1
            || $leaseSeconds > 3600 || $profileVersion === '' || $policy === '' || $system === '') {
            throw new InvalidArgumentException('Explicit bounded transcript text configuration required');
        }
    }
}
