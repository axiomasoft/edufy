<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Tenancy\EdufyHierarchyExtensionDecoder;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;

final readonly class ResolvedActorSegment
{
    public ActorSegment $segment;

    /** @param array<string, string> $hierarchyRefs
     * @param  list<string>  $proofSource
     */
    public function __construct(
        public CanonicalRef $subjectRef,
        public string $payerRef,
        public TenantKey $tenantKey,
        public array $hierarchyRefs,
        public ServiceContext $serviceContext,
        public array $proofSource,
    ) {
        $this->segment = $subjectRef->segment;
    }

    public function toSelection(ProfileRef $profile): Selection
    {
        $identity = new IsolationIdentity($this->tenantKey->type, $this->tenantKey->id ?? 'installation');
        $extensions = [new ExtensionRef(EdufyHierarchyExtensionDecoder::type(), 1, true, $this->hierarchyRefs)];

        return $this->tenantKey->isPlatform()
            ? Selection::single($identity, $extensions)
            : Selection::tenant($identity, $profile, $extensions);
    }
}
