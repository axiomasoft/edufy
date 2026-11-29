# Consent, review and retention

A student withdrawing consent raises three separate questions. Can another run use the data? Can an existing artifact appear in an aggregate? Which records can be erased? Identity supplies consent, Platform supplies lifecycle policy and erasure facts, and AiCore applies the decisions to its own records.

## Follow the scope

Knowledge observations carry a source school. Recommendations and summaries carry a school. A platform-level record has a null school. The cross-school knowledge aggregate exposes counts of topics, disciplines, sessions and errors, plus average mastery. Individual topic names and school records stay outside that response.

A revoked consent can block new profile writes while existing rows remain. For a deferred revocation, the cascade checks the subject, school, revocation revision, current authority and holds before its local transaction. A newer regrant skips the delayed action. A current revocation under legal hold excludes matching knowledge rows, recommendations and summaries from aggregates and preserves their contents. Without a hold, tombstoning requires human review. Payload cleanup follows the owning task for the selected school to avoid wiping the student's prompts from another school. Regrant permits subsequent writes and leaves previously tombstoned rows in that state. [ConsentCascadeDelivery](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Lifecycle/ConsentCascadeDelivery.php)

## Before sending student data to a provider

For a run naming a student, AiCore reads current school-scoped `personal_data` consent and checks for erasure requests at both school and platform scope. It makes these owner reads outside the local transaction. Lesson summaries and recommendations additionally require permission to update the learning profile. An earlier successful check at admission does not authorize every later use of the result. [RunDataAdmission](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Run/RunDataAdmission.php)

Interactive transfers have an additional decision about the adapter and destination. The transfer action first stores the primary voice or transcript record locally, then checks the requested adapter and media kind. An unknown combination fails. A recognized domestic adapter passes the residency check. For a foreign adapter, the gate consults the latest assessed recipient and notification, the recorded verdict and the agreement prohibiting model training. The school must enable `ai.allow_cross_border_interactive`. The strict branch for unknown or non-adequate destinations also checks the review deadline and school-scoped representative consent. A missing calendar or an open review window denies that branch.

A denied transfer can therefore leave a local primary collection record. An allowed decision calls the configured transfer port. The ordinary provider binds `RecordingInteractiveTransfer`, which records the invocation in memory in a non-production environment and refuses invocation in production. The built-in platform-context command `ai:cross-border:report` reads the recipient and notification register. For a specific transfer, distinguish the local collection, authorization decision and actual transport evidence. [Transfer action](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Compliance/DispatchInteractiveTransfer.php) · [Destination policy](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Compliance/CrossBorderInteractiveGate.php) · [Gate scenarios](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/tests/Feature/Compliance/CrossBorderGateTest.php)

## Review an individual artifact

The reviewer selects a student, episode, target type, target ID and school. The review action checks current authority. A withdrawal episode calls for exclusion from aggregates. An erasure episode calls for a tombstone decision. Both require an explicit reason.

The action resolves one target at a time under a student-level lock. An exact repeat returns the existing decision. A conflicting reason or decision fails. The stored resolution records who acted, their role, the target and the episode. A later withdrawal or erasure has its own episode and can produce new review work.

During erasure, the handler checks every relevant target for a human tombstone decision before clearing payloads. A reviewed recommendation can retain its identifier while its title, body and evidence are cleared. A legal hold preserves the content and excludes it from ordinary aggregates. Task and spending records can survive cleanup of the student input and output. Crisis records have a separate retention policy. [ConsentExclusionReview](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Profile/ConsentExclusionReview.php) · [AiErasureHandler](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Infrastructure/Erasure/AiErasureHandler.php)

## Respond to a biometric withdrawal

Hybrid media uses the platform-scoped `ai_video_biometric` consent. Voice processing reads its own `voice_processing` consent. A biometric withdrawal arrives as an event. The receiver commits a local intent first. A worker then rechecks current Identity consent and School memberships before enforcing the media ceiling in active sessions. A newer grant can preserve the current mode.

In the AI application, `ai:consents:apply` processes pending intents. Interrupted submissions and uncertain outcomes remain visible for explicit reconciliation with `ai:consents:reconcile --id=<intent-uuid> --reason="<reason>"`. The command checks the requested batch before effects and records the reason with the reconciliation. The operator runbook covers [health and recovery](/operations/runbooks/health-and-recovery). [Biometric consent cases](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/tests/Feature/Interactive/BiometricConsentEventTest.php)

## Identify which lifecycle paths run

The default AI catalog disables the privacy review queue and resolution, the personal erasure handler, and the interactive session and vision purge actions. The deferred cascade binds an unavailable authority adapter by default. These controls matter when answering whether an erasure request has actually been fulfilled.

`NativePersonalDataReviewTest` enables a component catalog and supplies owner facts to exercise scoped review, holds, concurrent resolutions and erasure. It also verifies refusal with the ordinary catalog. `NativeInteractiveRetentionTest` checks the platform retention floor, age boundary, scoped traversal and the records retained after erasure with explicit owner fixtures. The biometric reconciliation tests include a path using configured HTTP clients. Treat each of these as evidence for the path it exercises. [Review coverage](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php) · [Retention coverage](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/tests/Feature/Lifecycle/NativeInteractiveRetentionTest.php)
