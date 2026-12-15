# Edufy · Мастер-План Программы — Журнал прогресса (`PROGRESS.md`)

> **ACTIVE_PROFILE:** `full`
> **Допустимые профили:** `full` | `lane-a-free-tutor` | `lane-b-f01` | `lane-c-billium` | `lane-d-voice` | `phase-05-qual`
> **Переключение профиля:** `python3 plans/MASTER-PLAN/supervisor.py switch-profile <profile>`
> **Статус программы:** `28 / 28 DONE` · Подготовлено к старту (`2026-12-14`, `plans/ACTIVE.md` = `idle`).

## Реестр 28 карточек

| Task ID | Phase | Lane | Sub-Plan | Repo | Executor | Reviewer | Deps | Status | Merged SHA | Review Verdict | Notes |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `P0.1` | 00 | A | `EDUFY-AGENTOOLS` | `packages/agentools` | `astra-high` | `neon-high` | `—` | `DONE` | `02a7efe4daf4` | `APPROVED` | `agentools.core.v1, agentools.canon.v1` |
| `P0.2` | 00 | A | `EDUFY-AGENTOOLS` | `packages/agentools` | `astra-high` | `neon-high` | `P0.1` | `DONE` | `d133f6043da2` | `APPROVED` | `agentools.sqlite4.v1, agentools.ports.v1` |
| `P0.3` | 00 | A | `EDUFY-AGENTOOLS` | `packages/chatom` | `neon-high` | `codex-high` | `P0.2` | `DONE` | `4476b83760c5` | `APPROVED` | `chatom.history_source.v1` |
| `P0.4` | 00 | D | `EDUFY-LOQUM` | `packages/loqum` | `astra-high` | `neon-high` | `—` | `DONE` | `07fb1c1867d2` | `APPROVED` | `loqum.voice_v1` |
| `P0.5` | 00 | C | `EDUFY-BILLIUM-RUST` | `packages/billium-rust` | `astra-high` | `neon-high` | `—` | `DONE` | `e5f48b243457` | `APPROVED` | `billium.multiseller.v2, billium.host_tasks.v1` |
| `P0.6` | 00 | C | `EDUFY-BILLIUM-RUST` | `packages/billium-rust` | `astra-high` | `neon-high` | `P0.5` | `DONE` | `75d5c8a7ef3d` | `APPROVED` | `billium.laravel.v2, billium.import_39cf.v1` |
| `P0.7` | 00 | B | `EDUFY-AGENTOOLS` | `aifina` | `astra-medium` | `neon-high` | `—` | `DONE` | `5ad81255d7af` | `APPROVED` | `aifina.f01_output_schema.v1` |
| `P0.8` | 00 | B | `EDUFY-AGENTOOLS` | `flexcrm` | `neon-high` | `codex-high` | `P0.7` | `DONE` | `3434f94586ac` | `APPROVED` | `flexcrm.f01_lock.v1` |
| `P1.1` | 01 | A | `EDUFY-AGENTOOLS` | `packages/agentools` | `astra-medium` | `neon-medium` | `P0.2` | `DONE` | `68424062c08c` | `APPROVED` | `agentools.rust_bot.v1, agentools.voice_client_rs.v1` |
| `P1.2` | 01 | A | `EDUFY-AGENTOOLS` | `packages/agentools` | `hydrogen-xhigh` | `codex-medium` | `P0.2` | `DONE` | `efef85b5087b` | `APPROVED` | `agentools.php_bot.v1, agentools.voice_client_php.v1` |
| `P1.3` | 01 | D | `EDUFY-LOQUM` | `packages/agentools` | `hydrogen-xhigh` | `codex-medium` | `P0.4, P1.1, P1.2` | `DONE` | `fbaeda27a24a` | `APPROVED` | `agentools.voice_golden_smoke.v1` |
| `P2.1` | 02 | A | `EDUFY-TUTOR-LAB` | `edufy` | `neon-medium` | `codex-medium` | `P0.2, P0.3, P1.2` | `DONE` | `e6df19138a32` | `APPROVED` | `edufy.messenger_chatom_direct.v1` |
| `P2.2` | 02 | A | `EDUFY-TUTOR-LAB` | `edufy` | `neon-high` | `codex-high` | `P2.1` | `DONE` | `23dc460bc5eb` | `APPROVED` | `edufy.aicore_real_text.v1, edufy.payment_guard_port.v1` |
| `P2.3` | 02 | A | `EDUFY-TUTOR-LAB` | `edufy` | `neon-high` | `codex-high` | `P2.2` | `DONE` | `6933cb1654ad` | `APPROVED` | `edufy.handoff_pg_and_crisis.v1` |
| `P2.4` | 02 | A | `EDUFY-TUTOR-LAB` | `edufy` | `hydrogen-xhigh` | `codex-medium` | `P2.3` | `DONE` | `f586798b3764` | `APPROVED` | `edufy.tutor_lab_l0_l2.v1` |
| `P3.1` | 03 | C | `EDUFY-BILLIUM-RUST` | `edufy` | `neon-high` | `codex-high` | `P0.6` | `DONE` | `8413c71cc9c9` | `APPROVED` | `edufy.commerce_billium_facade.v1` |
| `P3.2` | 03 | C | `EDUFY-BILLIUM-RUST` | `edufy` | `neon-high` | `codex-high` | `P3.1` | `DONE` | `3ca480225e64` | `APPROVED` | `edufy.commerce_projections_and_relay.v1` |
| `P3.3` | 03 | C | `EDUFY-BILLIUM-RUST` | `edufy` | `neon-high` | `codex-high` | `P2.2, P3.2` | `DONE` | `dc9303781c01` | `APPROVED` | `edufy.aicore_paid_guard_and_ledger.v1` |
| `P3.4` | 03 | C | `EDUFY-BILLIUM-RUST` | `edufy` | `hydrogen-xhigh` | `codex-high` | `P3.2, P3.3` | `DONE` | `f3c983acc204` | `APPROVED` | `edufy.billium_cutover_tooling.v1` |
| `P4.1` | 04 | D | `EDUFY-LOQUM` | `edufy` | `neon-high` | `codex-high` | `P1.3, P2.2` | `DONE` | `f2d9721e8584` | `APPROVED` | `edufy.aicore_voice_v1.v1` |
| `P4.2` | 04 | D | `EDUFY-LOQUM` | `edufy` | `neon-high` | `codex-high` | `P4.1` | `DONE` | `b78de049d783` | `APPROVED` | `edufy.messenger_voice_playout.v1` |
| `P4.3` | 04 | D | `EDUFY-TUTOR-LAB` | `edufy` | `neon-high` | `codex-high` | `P2.2` | `DONE` | `fe1cbf14909d` | `APPROVED` | `edufy.knowkit_optin_and_cache.v1` |
| `P5.1` | 05 | Qual-A | `EDUFY-AGENTOOLS` | `packages/agentools` | `astra-high` | `neon-high` | `P1.1, P1.2, P1.3` | `DONE` | `d970b02c5703` | `APPROVED` | `qual.agentools_213_fuzzer_51m.v1` |
| `P5.2` | 05 | Qual-A/D | `EDUFY-TUTOR-LAB` | `edufy` | `astra-high` | `neon-high` | `P2.4, P3.3, P4.2, P4.3` | `DONE` | `a39a9b145e4e` | `APPROVED` | 0B/0M/1N |
| `P5.3` | 05 | Qual-C | `EDUFY-BILLIUM-RUST` | `packages/billium-rust` | `astra-high` | `neon-high` | `P0.6, P3.4` | `DONE` | `c2e7f2599dc6` | `APPROVED` | `qual.billium_shadow_rls_cutover.v1` |
| `P5.4` | 05 | Qual-D | `EDUFY-LOQUM` | `packages/loqum` | `astra-high` | `neon-high` | `P0.4, P1.3, P4.2` | `DONE` | `c20e3ba0f59f` | `APPROVED` | `qual.loqum_livekit_1_20_rooms.v1` |
| `P5.5` | 05 | Qual-A/D | `EDUFY-TUTOR-LAB` | `edufy` | `astra-high` | `neon-high` | `P5.2` | `DONE` | `047fadb86c42` | `APPROVED` | 0B/0M/1N |
| `P5.6` | 05 | Release | `ALL` | `edufy` | `astra-high` | `neon-high+owner-waiver` | `P0.8, P5.1, P5.2, P5.3, P5.4, P5.5` | `DONE` | `64b71b5c8825` | `APPROVED (Owner Waiver)` | 0B/0M/4N; pre-existing ledger/isolation/static-arch waived by owner |

## Хронология слияний (append-only, заполняется `supervisor-kit/merge-card.sh`)
- [2026-12-14 11:55 UTC] `P0.5` (packages/billium-rust) · sha=`e5f48b243457` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 12:05 UTC] `P0.4` (packages/loqum) · sha=`07fb1c1867d2` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 12:15 UTC] `P0.7` (aifina) · sha=`5ad81255d7af` · verdict=`APPROVED` · exec=`astra-medium` · rev=`neon-high`
- [2026-12-14 12:18 UTC] `P0.1` (packages/agentools) · sha=`02a7efe4daf4` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 12:41 UTC] `P0.2` (packages/agentools) · sha=`d133f6043da2` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 12:45 UTC] `P0.6` (packages/billium-rust) · sha=`015c5ebb04a1` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 12:52 UTC] `P1.1` (packages/agentools) · sha=`68424062c08c` · verdict=`APPROVED` · exec=`astra-medium` · rev=`neon-medium`
- [2026-12-14 13:44 UTC] `P1.2` (packages/agentools) · sha=`efef85b5087b` · verdict=`APPROVED` · exec=`hydrogen-xhigh` · rev=`codex-medium`
- [2026-12-14 14:21 UTC] `P1.3` (packages/agentools) · sha=`fbaeda27a24a` · verdict=`APPROVED` · exec=`hydrogen-xhigh` · rev=`codex-medium`
- [2026-12-14 14:43 UTC] `P0.8` (flexcrm) · sha=`3434f94586ac` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 15:02 UTC] `P5.1` (packages/agentools) · sha=`d970b02c5703` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 15:38 UTC] `P0.3` (packages/chatom) · sha=`4476b83760c5` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 17:12 UTC] `P3.1` (edufy) · sha=`8413c71cc9c9` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 17:56 UTC] `P2.1` (edufy) · sha=`e6df19138a32` · verdict=`APPROVED` · exec=`neon-medium` · rev=`codex-medium`
- [2026-12-14 18:49 UTC] `P2.2` (edufy) · sha=`23dc460bc5eb` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 19:19 UTC] `P2.3` (edufy) · sha=`6933cb1654ad` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 19:42 UTC] `P2.4` (edufy) · sha=`f586798b3764` · verdict=`APPROVED` · exec=`hydrogen-xhigh` · rev=`codex-medium`
- [2026-12-14 20:15 UTC] `P3.2` (edufy) · sha=`3ca480225e64` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 20:59 UTC] `P3.3` (edufy) · sha=`dc9303781c01` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 21:32 UTC] `P3.4` (edufy) · sha=`f3c983acc204` · verdict=`APPROVED` · exec=`hydrogen-xhigh` · rev=`codex-high`
- [2026-12-14 22:09 UTC] `P4.1` (edufy) · sha=`f2d9721e8584` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 22:37 UTC] `P4.2` (edufy) · sha=`b78de049d783` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 22:37 UTC] `P5.3` (packages/billium-rust) · sha=`c2e7f2599dc6` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-14 23:01 UTC] `P4.3` (edufy) · sha=`fe1cbf14909d` · verdict=`APPROVED` · exec=`neon-high` · rev=`codex-high`
- [2026-12-14 23:31 UTC] `P5.4` (packages/loqum) · sha=`c20e3ba0f59f` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high`
- [2026-12-15 09:36 UTC] `P5.2` (edufy) · sha=`a39a9b145e4e` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high` · 0B/0M/1N
- [2026-12-15 10:47 UTC] `P5.5` (edufy) · sha=`047fadb86c42` · verdict=`APPROVED` · exec=`astra-high` · rev=`neon-high` · 0B/0M/1N
- [2026-12-15 11:46 UTC] `P5.6` (edufy) · sha=`64b71b5c8825` · verdict=`APPROVED (Owner Waiver)` · exec=`astra-high` · rev=`neon-high+owner-waiver` · 0B/0M/4N; pre-existing ledger/isolation/static-arch waived by owner
