<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tenancy;

use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\ConnectionHygiene;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;

final readonly class EdufyTenantContextFacility implements Facility
{
    public function __construct(
        private TenantContextResolver $resolver,
        private EdufyHierarchyContext $hierarchy,
        private DatabaseManager $db,
        private bool $workerBoundary = false,
    ) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $state->put('prevDepth', $this->resolver->depth());
        $state->put('prevKey', $this->resolver->currentOrNull());
        $state->put('prevHierarchy', ['has_prev' => true, 'value' => $this->hierarchy->currentOrNull()]);
        $state->put('pushed_key', false);
        $state->put('set_hierarchy', false);

        $candidate = $context->candidate();
        $hierarchy = null;
        if ($candidate->kind === ContextKind::Central) {
            $key = TenantKey::platform();
        } else {
            $isolation = $candidate->context;
            if ($isolation === null || ! in_array($isolation->mode, [IsolationMode::Tenant, IsolationMode::Single], true)) {
                throw new RuntimeException('edufy_tenant_missing_candidate');
            }
            $key = EdufyScopedContextResolver::tenantKey($isolation->identity);
            foreach ($isolation->extensions as $extension) {
                if ($extension->type === EdufyHierarchyExtensionDecoder::type()) {
                    $hierarchy = new EdufyHierarchy(EdufyHierarchyExtensionDecoder::toWireSnakeCase($extension->refs));
                }
            }
        }
        $state->put('targetKey', $key);
        $state->put('targetHierarchy', $hierarchy);
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $this->resolver->push($state->get('targetKey'));
        $state->put('pushed_key', true);
        $this->hierarchy->set($state->get('targetHierarchy'));
        $state->put('set_hierarchy', true);
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('set_hierarchy') === true) {
            $this->hierarchy->set($state->get('prevHierarchy')['value']);
        }
        if ($state->get('pushed_key') === true) {
            while ($this->resolver->depth() > $state->get('prevDepth')) {
                $this->resolver->pop();
            }
        }

        if ($this->workerBoundary || $this->resolver->depth() === 0 || $context->previous()->kind === ContextKind::Missing) {
            foreach ($this->db->getConnections() as $connection) {
                if ($connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0) {
                    throw new RuntimeException('edufy_open_transaction_on_tenant_restore');
                }
            }
            ConnectionHygiene::resetAll($this->db);
        }
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        $actual = $this->resolver->currentOrNull();
        $previous = $context->previous();
        $identity = $previous->context?->identity;
        $matchesPrevious = match ($previous->kind) {
            // A legacy runFor() may surround the outermost TenantRuntime frame.
            // Its saved key and depth are verified below even when the SDK had no frame.
            ContextKind::Missing => true,
            ContextKind::Central => $actual?->isPlatform() === true,
            ContextKind::Active => $actual !== null && $actual->type === $identity->namespace && $actual->id === $identity->id,
        };
        $savedKey = $state->get('prevKey');
        $savedHierarchy = $state->get('prevHierarchy')['value'];
        $hierarchy = $this->hierarchy->currentOrNull();
        if ($this->resolver->depth() !== $state->get('prevDepth') || ! $matchesPrevious
            || $actual?->type !== $savedKey?->type || $actual?->id !== $savedKey?->id
            || ! ($hierarchy?->equals($savedHierarchy) ?? $savedHierarchy === null)) {
            throw new RuntimeException('edufy_tenant_restore_verification_failed');
        }
    }
}
