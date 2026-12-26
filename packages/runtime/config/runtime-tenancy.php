<?php

declare(strict_types=1);

return [
    'extension_type' => 'edufy:hierarchy',
    'binding_resource_ref' => 'edufy:scoped',
    'hierarchy_decoder_id' => 'edufy:hierarchy-decoder',
    'participant_id' => 'edufy:tenant-context',
    'queue_handlers_binding' => 'edufy.queue.handlers',
    'queue_signing_context' => 'edufy:tenant-queue',
    'session_store' => 'edufy_session',
    'wire_deadline_middleware' => 'edufy.wire.deadline',
    'invalid_host_uuid_code' => 'edufy_invalid_host_uuid',
    'namespaces' => ['school', 'ministry', 'club', 'person'],
    'wire_keys' => [
        'schoolId' => 'school_id',
        'ministryId' => 'ministry_id',
        'regionId' => 'region_id',
        'networkId' => 'network_id',
        'portalId' => 'portal_id',
        'ownershipKind' => 'ownership_kind',
        'billingMode' => 'billing_mode',
        'serviceContext' => 'service_context',
    ],
];
