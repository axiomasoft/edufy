# P7.3 verification

Date: 2026-09-15

## Green acceptance carriers

- `make test-preflight` — Docker app/pgsql/redis healthy; PDO reached isolated
  `edufy_test` database.
- `php scripts/test-artisan.php --compact tests/Feature/Clubs/Membership/ClubMembershipProcessTest.php tests/Feature/Clubs/Schema/ClubsSchemaTest.php tests/Arch/ClubMembershipContractsTest.php tests/Arch/ClubVettingContractsTest.php tests/Feature/Platform/Events/DomainEventsTest.php`
  — 34 passed, 370 assertions. It covers all named P7.3 FSM/process AC,
  event-registry validation, and the outbox relay's inbox failure semantics.
- `vendor/bin/pint --test` over changed Clubs/Identity/test paths — passed.
- `jq empty` for Clubs and Contingent event registries; `git diff --check` — passed.

The project Pest wrapper reports exit code 1 even when its structured result is
`{"result":"passed","tests":5,"passed":5,"assertions":20,"warnings":3,
"warning_details":[]}`. The same happens for direct `vendor/bin/pest` and
`artisan test`; test output and structured verdict are green. No assertion or
warning detail is suppressed by P7.3.

## AC evidence

- parent request → named `club.activate` → active and two enrollment outbox events;
  direct StateMachinePort invocation is rejected;
- capacity full leaves second request pending;
- minor self-enrollment is rejected until `recordParentApproval`, then activates;
- terminal `left` request is not revived: retry creates a different row;
- `contingent.school_enrollment.closed` leaves only school-A memberships and sets
  the exact reason; school-B and external memberships remain active; repeated
  delivery does not mutate a second time.
