<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Cutover;

use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Contracts\SpecRevision;
use Billium\Contracts\Data\Envelopes\Capabilities;
use Billium\Core\Contracts\Modules\ModuleRegistry;
use Billium\Core\Contracts\Runtime\ContractCapabilities;
use Billium\Core\Data\Runtime\Caller;
use Billium\Platform\Internal\Inbox\InboxEnvelope;
use Illuminate\Database\Connection;
use RuntimeException;

final readonly class CreditUnitCapabilityCheck
{
    public function __construct(private ContractCapabilities $runtime, private ModuleRegistry $registry) {}

    public function verifyCreditUnitScale4(Capabilities $capabilities, int $expectedCreditScale = 4): void
    {
        if ($expectedCreditScale !== 4 || $capabilities->specRevision !== '2027-01'
            || ! in_array('credit', Codec::forRevision('2027-01')->supportedUnits(), true)) {
            throw new RuntimeException('billium_credit_scale_4_unavailable');
        }
    }

    /** Embedded commerce has no Billium HTTP server. Describe the installed modules and registered event contracts. */
    public function capabilities(Connection $db, Caller $caller): Capabilities
    {
        $revision = $this->runtime->currentSpecRevision();
        $versions = $modules = $catalogs = $consumes = $emits = $declaredEvents = [];
        $installed = $db->table('commerce.billium_module_state')->where('installation_ref', $caller->installationRef)
            ->where('state', 'accepting')->pluck('schema_version', 'module_id');
        foreach ($this->registry->manifest()->modules as $module) {
            if ($this->runtime->isModuleEnabled($module->moduleId) && $installed->has($module->moduleId)
                && $module->supportedSchemaWriteRange->contains((int) $installed[$module->moduleId])) {
                array_push($consumes, ...$module->consumes);
                array_push($emits, ...$module->emits);
                foreach ($module->publicEvents as $declaration) {
                    $declaredEvents[$declaration->eventContractRevision.':'.$declaration->envelopeSchema.':'.$declaration->eventType] = true;
                }
                $versions[$module->moduleId] = $module->moduleApiVersion;
                $modules[] = ['module' => $module->moduleId, 'apiVersion' => $module->moduleApiVersion];
            }
        }
        $events = $db->table('commerce.billium_event_contract')->where('status', 'registered')
            ->whereIn('owner_module_id', array_keys($versions))->orderBy('contract_revision')->orderBy('event_type')->get();
        foreach ($events as $event) {
            $key = $event->contract_revision.':'.$event->envelope_schema;
            unset($declaredEvents[$key.':'.$event->event_type]);
            $catalogs[$key] ??= ['eventContractRevision' => $event->contract_revision, 'envelopeSchema' => $event->envelope_schema, 'eventTypes' => []];
            $catalogs[$key]['eventTypes'][] = $event->event_type;
        }
        if ($declaredEvents !== []) {
            throw new RuntimeException('billium_event_catalog_incomplete');
        }
        $outgoing = isset($versions['execution']) && config('billium.execution.outgoing_enabled') === true;
        $body = [
            'schema' => Capabilities::SCHEMA, 'installationRef' => $caller->installationRef, 'environment' => $caller->environment,
            'specRevision' => $revision, 'specHash' => SpecRevision::HASHES[$revision], 'serverApiVersion' => '1',
            'acceptedCommandSchemas' => array_values(array_unique($consumes)), 'producedResponseSchemas' => array_values(array_unique($emits)),
            'eventSchemas' => array_values(array_unique(array_column($catalogs, 'envelopeSchema'))),
            'enabledModules' => $modules, 'moduleApiVersions' => (object) $versions,
            'features' => ['charge' => $outgoing, 'refund' => $outgoing, 'find' => isset($versions['execution']),
                'receipt' => isset($versions['platform']), 'document' => isset($versions['documents']), 'execution' => $outgoing],
            'effects' => ['sale' => $outgoing, 'authorize' => $outgoing, 'capture' => $outgoing,
                'voidAuthorization' => $outgoing, 'cancel' => $outgoing],
            'limits' => ['maxBodyBytes' => InboxEnvelope::MAX_BYTES, 'maxDepth' => 512], 'lookupCompletenessPolicyRef' => 'BC-ENV-16',
            'catalogs' => array_values($catalogs), 'selectionMode' => 'explicit',
        ];
        $codec = Codec::forRevision($revision);
        $body['digest'] = $codec->digest($body);

        return $codec->decode($codec->canonicalize($body));
    }
}
