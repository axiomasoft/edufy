# Historical school facts replay

This additive foundation replays the existing School-owned daily and contingent
feed into `analytics.school_facts.published` v1. It does not attest history coverage,
change Government's complete-only local selection, or remove its owner fallback.
No production command, data mutation, or cutover was performed for this change.

## Available authoritative data and remaining gaps

- `GovernmentSchoolFactsReader::dailyFacts` reads an existing
  `jrn_school_analytics_daily` projection plus dated class enrollment and employment
  intervals. A projection establishes known daily metrics, not completeness of
  attendance, marks, enrollment or employment history. The feed retains `partial`
  when a projection is present and `missing` when it is absent.
- `GovernmentSchoolFactsReader::contingentCounts` reads School-owned enrollment
  intervals and their entry/exit bases, class grades and dated employment. These
  are real known counts; there is no owner attestation that every historical
  episode was imported. It therefore retains `partial`, including zero counts.
- `SchoolJournalAnalyticsReader` supplies only attendance rate and average mark,
  with no source coverage watermark or immutable historical revision.
  `SchoolAnalyticsJob` also consults current moderation and enrollment request
  counts and other remote owners. Running that job as historical Government
  backfill would mix periods and would not prove family completeness.
- Report facts still lack attested historical staff category/education coverage.
  This replay does not extend to report or academic-year forms.

Complete local daily/contingent selection remains blocked on owner-defined,
tenant- and period-specific source coverage evidence for **every** field in the
family, including empty periods and later corrections. A closed calendar period,
published event or replay checkpoint is not that evidence. No complete flag or
coverage attestation is introduced here.

## Operation and progress

Preview without SQL or publication:

```sh
php apps/school/artisan analytics:school-facts-replay \
  --school=<school-uuid> --from=2024-10-01 --to=2024-10-31 \
  --form=contingent_counts --year-start=2024-09-01 --limit=7 --dry-run
```

An intentional write uses `--confirm` instead of `--dry-run`. Only an explicit
school UUID and valid dates strictly before today in UTC are accepted. Each batch
attempts at most `--limit` dates (default 31, maximum 366); `--after` is an
exclusive date cursor within the original range. Validation finishes before any
batch write. `Next batch: --after=...` names the next cursor.

Each date reads the existing local owner feed inside its school's tenant scope.
The existing publisher validates the unchanged event contract and applies the
feed's suppression result. It appends the outbox event in the same transaction as
`jrn_school_fact_publications`, keyed by school and canonical request hash. The
checkpoint records `published_at` and the actual owner `result_meta`, including
`partial` or `missing`; it has no source completion marker. Competing invocations
serialize on the checkpoint. A failed publication rolls back both writes, while
earlier successful dates remain committed. Migration rollback refuses to discard
nonempty checkpoint custody.

Reinvoke the same range to skip durable publications and resume a failed date;
or use the printed cursor for the next bounded batch. `--refresh` intentionally
recomputes and republishes checkpointed requests, including previously missing
daily projections and partial counts corrected at the source. Unchanged fact
revisions remain stable. Daily suppression thresholds are part of request identity.
Missing daily projections are published as missing; no projection, synthetic
metric or historical source row is created. Refresh is required to revisit them.

The command populates publication/delivery coverage only. Government's existing
consumer can retain these envelopes for diagnostics, but partial/missing envelopes
continue to use the existing fallback. No reduction in complete-only fallback is
claimed by this foundation.

## Scoped verification

`HistoricalSchoolFactsReplayTest` passed: 24 new cases, 113 assertions, 3.86 s
in the runner. The isolated PostgreSQL and tools containers used rootless Docker,
compose project `edufy-p411-facts-1028-replay` and stable
`TEST_RUN_ID=p411facts1028replay`. The runner removed its marked test database;
the compose project is removed after verification.

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock \
EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p411facts1028replay \
docker compose -f docker/compose.tools.yaml -p edufy-p411-facts-1028-replay \
  --profile db run --rm --no-deps -T test module Analytics --suite integration \
  --filter=HistoricalSchoolFactsReplayTest \
  --out=audits/target-architecture/p411-facts-20261028/replay-result.json
```

The receipt and `replay-test.txt` cover actual interval counts, scope isolation,
suppression, missing projections, batch limits, cursor and durable resume,
refresh/corrections with stable revisions, SQL-free preview, invalid input,
atomic publication failure and refusal to roll back populated checkpoint custody.
No unchanged tests, full gates, or withheld acceptance check were run. Prior
evidence for unchanged publication behavior remains the existing ledger receipt
`storage/hybrid/p411-u1-school-facts/result.json`; it is not a fresh test result.
