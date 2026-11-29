# Service ownership

Start with the fact that needs to change. For a class transfer, Identity supplies the canonical person, SchoolOrg identifies the classes, and Contingent records the change in enrollment. All three facts have a school-facing use, but each writer has a different responsibility.

## Domain owners

The service ID names the application under `apps/` and the directory under `modules/`. Module names below match the Composer packages' source directories.

| Service | Modules | Authority |
| --- | --- | --- |
| `school` | SchoolOrg, Contingent, Timetable, Journal, Analytics, Clubs | School structure and internal documents, membership, schedules, academic records, derivative school metrics and extracurricular activities. |
| `identity` | Identity | Accounts, canonical identities, sessions, credentials, parent links and consent history. |
| `government` | Government | Ministry hierarchy, jurisdiction, government staff authority and regulatory reporting. |
| `content` | Library, ContentStudio, Tutoring | Source materials and learning content publication. The manifest designates Library and Tutoring as skeleton modules. Library defines the corpus release port and binds it to an unavailable adapter by default. ContentStudio serves published knowledge passages. Tutoring reserves a module boundary. |
| `ai` | AiCore | AI runs, teaching tasks, tutoring sessions, metering and AI-generated artifacts. |
| `commerce` | Billing, Marketplace | Entitlements, reservations and settlement, author listings, purchases and marketplace transactions. |
| `community` | Social, Messenger | School social content and audience rules, messaging policy, channels and held messages. |
| `moderation` | Moderation | Prescreen decisions, held-content review, sanctions and appeals. |
| `public` | Showcase | Public school pages, news, enrollment leads and the public view of published school facts. |
| `files` | Files | Attachments, file visibility, binding, publication and investigation holds. |
| `notifications` | Notifications | Delivery intents, preferences, channels, digests and mandatory delivery rules. |
| `platform` | Platform | Setting definitions and values, lifecycle coordination, erasure and retention controls. |

A service can contain several bounded contexts. Within School, for example, a Journal absence remains a Journal fact while Analytics can use it in an aggregate. Check the owner module's migrations, provider and `CONTEXT.md` before changing an underlying record.

## Browser-facing applications

`student` hosts the student authentication surface. Its routes relay login, session and logout to Identity and exchange a login session for an audience-bound credential. Identity owns validity and revocation. The BFF holds the opaque proof in an encrypted server-side session and validates it online. The `AuthResponses` middleware guards the entire browser route group. With the default `STUDENT_AUTH_ENABLED=false`, even the HTML landing and workspace routes return HTTP 503 before reaching their controllers.

The same BFF exposes `/workspace` and routes for learning sessions, text turns, voice continuity and assisted processes. See `apps/student/routes/web.php` for the browser contract. Each group delegates to a relay port. The default workspace, text, voice and assisted-process bindings return unavailable until their owner relays are supplied.

`admin` is the staff-facing composition root. Its manifest declares HTTP and console roles, zero domain modules and an empty contract inventory. Both BFFs have `db.schema` set to null. Their manifests live in `apps/student/service.json` and `apps/admin/service.json`.

## Follow a dependency

1. Open `apps/<service>/service.json`. Its module inventory, database configuration, process roles and provided or consumed contracts define the service boundary.
2. Open `architecture/generated/modules/<Module>.json` for the generated module inventory. Use `architecture/generated/dependencies.json` for the dependency graph.
3. For a foreign owner, look up the operation or event under `contracts/<owner>/`, then locate its binding and a producer test. A declared dependency alone can still resolve to an unavailable adapter.
