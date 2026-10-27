# P4.11 scoped contract evidence, 2026-10-28

The original 33 findings contain **zero findings attributable to P4.11 facts or
jurisdiction contracts**. A separate, current P4.11 export defect was found:
School's AsyncAPI omitted Government from the consumers of
`analytics.school_facts.published.v1`. Only that channel's consumer declaration
is repaired. There is no global contract PASS claim.

## Actual original receipt

The existing receipt was located at
`/home/vostrikov/projects/edufy-orch-p411/storage/hybrid/p411-u1-school-facts/contracts-check.json`,
beside `contracts-check.log` and `contracts-export.json`. The log ends with
`errors:33`; the separate historical export receipt has `errors:0`. Neither gate
was rerun. The receipt is preserved byte for byte as
[original-contracts-check.json](original-contracts-check.json), SHA-256
`61d1fbb737effdc0754524978d12a8715e8b852c6b2ce07019e98a21ea934095`.
These are historical results, not results for this tree. No plan files were read.

Numbering below is the one-based position in the receipt's `findings` array.
Every finding is accounted for; matching the School service or Analytics module
alone does not attribute a finding to the new facts boundary.

| Findings | Actual subject | P4.11 attribution |
| --- | --- | --- |
| 1–7 | AI/Commerce operation implementation declarations and AI agents response backslashes | Unrelated owner contracts |
| 8–12 | AI, Commerce, Moderation provides declarations | Unrelated service manifests |
| 13–17 | Commerce reservation methods in the AI consumer interface | Unrelated reservation boundary |
| 18–19 | `school.prescreen_port.start` consumer interface / unavailable adapter | Existing prescreen boundary, unchanged by U1 |
| 20–25 | AI Billing/credit/identity client calls | Unrelated consumer boundaries |
| 26–28 | Marketplace Moderation client calls | Unrelated consumer boundaries |
| 29 | Messenger Moderation client call | Unrelated consumer boundary |
| 30 | ContentStudio credit reservation client call | Unrelated consumer boundary |
| 31–32 | Analytics `HttpCreditLedger` calls `commerce.credit_accounts.resolve` and `commerce.ledger.read` | P4.10 credit boundary, unchanged by U1 |
| 33 | Analytics `HttpSchoolModerationAnalyticsReader` calls `moderation.case_status.read` | Existing moderation boundary, unchanged by U1 |

The U1 implementation is already present as `abcef004` (also `1c2e9f99` in the
original branch). Its `operations.json` diff adds only `school.facts.read`;
`school.prescreen_port.start` is untouched. The prescreen request schema dates to
`144bf02e`. Comparing `1c2e9f99^` to `abcef004` gives no diff for either Analytics
client named in findings 31–33. Their preceding changes are `89e04d31` (Commerce)
and `e080f8b0` (Moderation). No finding names `school.facts.read`, any of the four
`school.government_school_facts.*` operations, `analytics.school_facts.published`
or `gov.school.jurisdiction_changed`.

The existing schema references deliberately reuse the four legacy
`government-school-facts.*` definitions. The consolidated request selects
fields from those request definitions; its response and the facts event select
the result definitions and discriminate by `meta.form`. Reuse alone is not a
broken reference. The bounded proof resolves their entire reference closure,
including branches not selected by the published daily example.

## Isolated current correction

`apps/government/service.json` declares consumption of
`analytics.school_facts.published`, introduced by `1d10a92d`. The AsyncAPI last
changed in U1 (`abcef004`) and still listed `x-edufy-consumers: []` for that
channel. A search for the exact event in `apps/*/service.json` finds its School
producer and Government consumer only.

`tools/bin/contracts:426–461` derives AsyncAPI event consumers from service
manifests, sorts and deduplicates them. Applying that existing rule only to this
channel yields `["government"]`. The generated channel now declares exactly
that list. No full export or mass regeneration was performed; other channels
and their existing drift are preserved. The HTTP export intentionally derives
consumers from operation ports (`tools/bin/contracts:394–398`), so the empty
port list for `school.facts.read` is not changed speculatively.

No wire schemas, handlers, publications, deduplication, completeness rules or
fallback selection code changed. The legacy HTTP fallback remains selected for
incomplete delivered facts in `DeliveredGovernmentSchoolFacts::complete()`.
No runtime fallback or historical backfill test was rerun.

## Bounded proof

[tests/contracts.php](tests/contracts.php) runs with the repository's actual
`SchemaValidator` / Opis library, using host PHP 8.4. It covers only the five
facts operations, the two integration events and their schema reference closure:

- Declared School provides / Government consumes for the facts operations.
- Operation request/response examples and all four consolidated request forms.
- Legacy HTTP, consolidated HTTP and event payloads for complete, partial and
  missing facts, including a null academic year and empty count objects.
- Rejection of missing provenance, an unknown request form and mismatched event
  facts/form. These are synthetic schema examples, not claims of historical
  source completeness.
- Both event examples, producer/consumer declarations, scoped AsyncAPI consumer
  parity and schema/operation references. The facts-event parity assertion fails
  against the original empty consumer list, directly covering the correction.
- Resolution of all referenced files and JSON pointers, including every variant.

Run once from the repository root:

```sh
php8.4 -l audits/target-architecture/p411-contracts-20261028/tests/contracts.php
php8.4 audits/target-architecture/p411-contracts-20261028/tests/contracts.php > audits/target-architecture/p411-contracts-20261028/scoped-tests.json
git diff --check
```

The fresh result is in [scoped-tests.json](scoped-tests.json): **38 checks,
zero failures, exit 0**. PHP 8.4 syntax validation also exited 0. The copied
receipt's SHA-256 matches the original. V1 is withheld and remains the
conductor's acceptance check. No broad contracts check, global export check,
unchanged application suite, provider CLI or subagent was run.
