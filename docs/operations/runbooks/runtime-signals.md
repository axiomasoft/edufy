# Diagnose service health

Start with the affected service and role. A request can reach the HTTP process while its database is unavailable. A scheduler can report progress while a particular scheduled delivery remains unresolved. The following checks distinguish those cases.

## Locate the failing component

| Symptom | Check | Meaning |
| --- | --- | --- |
| HTTP connection fails | `make prod-doctor SERVICE=school-http` | Checks the running container and its configured health, then calls `/up` inside that container. If that succeeds, inspect the route between the caller, TLS proxy and service. |
| HTTP responds but writes fail | Request `/ready` on the affected service | A schema owner checks its connection and local outbox. A schema-free BFF only reports its process. Use the response's `checks` object to locate the failure. |
| Jobs appear stuck | `make prod-doctor SERVICE=school-worker` | The worker heartbeat records a queue loop or processed job. A healthy idle worker can have zero completed jobs. Inspect queue selection and the outstanding domain work. |
| An expected scheduled action is missing | Check the service's scheduler container, then inspect the command outcome | The scheduler heartbeat records completion of `schedule:run`. Domain commands can report unresolved work independently. |
| One owner is unavailable to a caller | Follow the correlation ID at the caller and the destination | Each service checks only its own dependencies on `/ready`. A caller can be ready while one remote operation fails. |

From a shell with the release environment, run a request in the existing HTTP container. Select the same Compose file used by the rollout. Using `exec` targets the running process's network and filesystem. Inspect the JSON body even when the response status is 503.

```bash
compose_file=compose.prod.yaml
if [ "${EDUFY_SECRET_MODE:-env}" = files ]; then compose_file=compose.prod.files.yaml; fi
docker compose --env-file "$RELEASE_BUNDLE/admitted.env" -f "$compose_file" \
  exec -T school-http curl -sS -w '\nHTTP %{http_code}\n' http://127.0.0.1:8080/ready
make prod-artisan SERVICE=school ARGS="runtime:metrics"
```

## Interpret the transport metrics

`runtime:metrics` reports one service's counts. Outbox `pending` and `delivering` identify unfinished work. `oldest_unsent_age_seconds` measures time since the oldest such event occurred. `dead` counts exhausted or terminal local rows. The inbox reports total processed rows and rows processed within the last hour. A missing carrier table produces a null metric. A schema-free application returns null for both groups.

The default readiness limits are 300 seconds and zero dead rows. An age of exactly 300 seconds passes. At 301 seconds, `checks.outbox_age.status` becomes `fail` and the endpoint returns 503. A database connection failure appears under `checks.database`; a failure reading outbox metrics appears under `checks.outbox`. Use two observations over time to distinguish a rising backlog from a brief burst. For School and Government, inspect the minute schedule for `edufy:outbox:sweep`, the scheduler logs and any `domain-event.delivery-failed` warnings. For recipient-specific incidents, continue with [delivery recovery](./health-and-recovery.md).

## Inspect a heartbeat

The generated worker health check uses a 180-second age limit. The scheduler uses 150 seconds. Run the diagnostic in the affected container since the heartbeat file lives in that container's temporary directory.

```bash
docker compose --env-file "$RELEASE_BUNDLE/admitted.env" -f "$compose_file" \
  exec -T school-worker php artisan runtime:progress-check worker --max-age=180
```

The command reports the role, service, age, limit and reason as JSON. For `missing`, check whether the role started and could write to its temporary directory. For `stale`, inspect the last queue or scheduler activity. For `nonzero_exit`, inspect the failed command. A `future_timestamp` merits checking clock alignment.

## Trace a request

The HTTP middleware accepts a UUID in `X-Correlation-Id`, generates one when necessary and echoes it in the response. The JSON log channel writes UTC time, level, service, module, operation, trace ID, correlation ID, tenant scope, error code and message to stderr. Production Compose sets the default log level to `warning`. Capture the service, role, UTC time, correlation ID and operation from the incident. Use them to find associated records before increasing log verbosity.

Structured context masks recognized sensitive keys, including `authorization`, `token`, `actor_credential`, `prompt` and `transcript`. Free-form message text can still contain material a caller interpolates into it. Use reason codes and correlation identifiers when recording an incident.

The runtime behavior is exercised in `packages/runtime/tests/ReadinessTest.php`, `ProgressCheckTest.php` and `LoggingTest.php`. Container health definitions come from `tools/bin/compose-prod`.
