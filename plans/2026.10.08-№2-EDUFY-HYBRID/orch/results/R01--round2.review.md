[orch] 2026-10-17T00:20:00Z adhoc@367bdfc520ad review.1 finish: one pass done, composing verdict

I made one read-only pass over the F3 correction (`3d013bb8..03841974`, two files). I did not rerun the test matrix. I read the code and the recorded evidence logs instead. The working tree is clean, `git diff --check` exits 0, and the candidate file hashes match `R01--fix.json`.

**What I checked**

- **Parity with the old reader.** The new `latestVisible` agrees with `visibleRows()[0]` on every case I traced.
  - Window and school-scoped disappearance, and the `complete` source filter, match.
  - The ministry and school filters are applied in the Eloquent read.
  - Cycle, missing and unverified ancestry give the same exceptions.
  - A null head returns null.
  - Ties across generations cannot happen, because a newer in-scope link covers any date its own row has. The unique index prevents ties inside one generation.
- **Recursive read.** `UNION` ends a cyclic chain, and the PHP walk then reports the cycle. `window_from` and `window_to` are `date` columns, so the raw string comparisons are safe. Generation ids are uuids, so `array_keys` and `whereIn` types are fine.
- **Tenant SQL guard** (`TenantSqlGuard`). The raw CTE touches only `gov_projection_generations`, which has no `school_id`, and the pseudo-relation `lineage`. The guard's `school_id` probe returns false for both, so the statement passes. The school-carrier table is read through Eloquent.
- **Query counts.** The logs show 3/61/731 stepwise for 1/30/365 generations, and 3/3/3 for the new code. The same logs show 41 tests / 360 assertions, 3 / 49 scoped and 1 / 2 for the baseline. The isolation receipt shows exit 0 inside the tools container.
- **Corruption fixture.** It disables the immutability trigger, corrupts one row, then restores the three mutated columns and re-enables the trigger in `finally`. It can leave state behind only if the restore itself fails.

**Scope**

- Closure of confirmed F3 holds for the available scope.
- Rejected F1, F2 and F4 are untouched.
- The original acceptance items stay OPEN: Q01/F08/F12, Q03/Q04/F09 and Q05/F11. This review does not close them. The Q06 empty-eligible export basis remains an uncertain product policy.
- MinistryAccessTest and GovernmentAcceptanceTest are deferred and are not counted as passes.

No findings block acceptance.

```review-findings
{"verdict": "GREEN",
 "findings": [],
 "questions": [
  "GovMinistrySchoolStatsDaily.php:~166 `whereIn(generation_id, array_keys($newerThan))` binds one parameter per in-scope accepted generation, and `$newerThan[$id] = $windows` copies a growing array each iteration (O(n^2)). Is there a documented upper bound or pruning policy for accepted-lineage length? At realistic sizes (hundreds to low thousands) this is harmless. It would only matter near the PDO limit of 65535 binds, so I treat it as a design question, not a defect.",
  "The first call per process adds one extra catalog probe for the `lineage` relation name, so it costs 4 statements instead of 3. The test warms this up deliberately. Is that acceptable for the 'constant 3 round trips' claim, or should the claim read 'constant, plus one first-use probe'?"
 ],
 "residual_risk": "The consumer path (MinistrySchoolDashboardReader) is covered only through test helpers that call latestVisible directly, because MinistryAccessTest and GovernmentAcceptanceTest are deferred (pending:D2.1). The original acceptance items (Q01/F08/F12, Q03/Q04/F09, Q05/F11) stay open on their known external-protocol blockers, and Q06 stays an uncertain product policy. This GREEN covers only the F3 correction closure plus adjudication of the previous findings. It does not close the original group acceptance."}
```
