# Service manifest

A service has two manifests. Composer resolves the PHP packages installed in the application. The service manifest describes how that application participates in Edufy.

## Composer identity

The application in `apps/government/` declares these fields in its Composer manifest.

```json
{
  "name": "edufy/app-government",
  "type": "project"
}
```

## Government service manifest

The owner declares its modules, data classification, database capabilities, worker queues and the contracts it provides and consumes. A caller adding a wire operation updates its own consumption list and the owner's contract. The workspace uses these relationships to select affected services.

```json
{
    "id": "government",
    "display_name": "government",
    "domain": "government",
    "criticality": "tier-1",
    "data": {
        "classifications": [
            "pii",
            "aggregated"
        ]
    },
    "kind": "owner",
    "modules": [
        "Government"
    ],
    "skeleton_modules": [],
    "suites_absent": [
        "Government:unit"
    ],
    "db": {
        "schema": "government",
        "sql_capabilities": [],
        "sql_capability_consumes": [
            "K1",
            "K2"
        ]
    },
    "processes": {
        "http": {},
        "worker": {
            "queues": [
                "government"
            ]
        },
        "scheduler": {},
        "console": {}
    },
    "provides": {
        "http": [
            "government.jurisdictions.change",
            "government.jurisdictions.read",
            "government.reports.request",
            "government.reports.status",
            "government.tenants.read",
            "government.territories.read",
            "government.vetting.approval_status",
            "government.vetting.approve",
            "government.visibility.check"
        ],
        "events": [
            "gov.school.jurisdiction_changed",
            "gov.vetting_notification.requested"
        ]
    },
    "consumes": {
        "http": [
            "files.attach_file.attach",
            "files.attachments.prepare",
            "files.attachments.status",
            "files.downloads.authorize",
            "files.replace_attachments.replace",
            "files.uploads.create",
            "identity.global_grants.holders",
            "identity.principal.resolve",
            "identity.principals.validate",
            "moderation.prescreen.request",
            "moderation.prescreen.status",
            "platform.lifecycle_school_directory.read",
            "platform.settings.snapshot_v2",
            "school.facts.read"
        ],
        "events": [
            "analytics.school_facts.published",
            "platform.settings.snapshot_changed"
        ]
    },
    "runtime": {
        "php": "^8.6",
        "dont_discover": [
            "*"
        ],
        "discover_events": false,
        "packman_auto_load_migrations": false,
        "octane_forbidden": true,
        "forbidden_packages": [
            "axiomasoft/corex"
        ]
    }
}
```

The documentation check validates this example against the service schema and compares it with `apps/government/service.json`.
