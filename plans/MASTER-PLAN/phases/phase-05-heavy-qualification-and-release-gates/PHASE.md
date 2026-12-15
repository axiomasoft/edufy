# Phase 05 — Тяжёлая квалификация, PG19, LiveKit, нагрузка A8, рубрика L4 и финальный Release Gate

> **Цель фазы:** вынесенная в конец программы тяжёлая, длительная и инфраструктурная верификация **поверх уже написанного и локально проверенного кода Фаз 00–04** (точно по принципу: *«максимально быстрое написание кода в Фазах 00–04 с микро-страховками F1–F4, а все длинные прогоны, Docker PG19, LiveKit, 213 векторов, 51 мутант, shadow-diff, нагрузка A8 и слепая рубрика L4 — в финальной Фазе 05»*).
> **Закон `AGENTS.md`:** все логи живых прогонов Edufy сохраняются под `storage/hybrid/master-plan/phase-05/<task_id>/`. Никаких скрытых заглушек (проверяется манифестом `TutorLabRunManifest` и `workspace check`).
> **Закон ревью:** ВСЕ карточки Фазы 05 — релизные гейты, поэтому каждая карточка ревьюится кросс-семейной моделью строго на уровне **`high`** (а финальная `P5.6` требует двойной подписи `codex/gpt-6.3-astra (xhigh)` + независимого `agy/gemini-4-neon-high`).

| Task ID | Lane | Репозиторий | Executor | Reviewer | Зависимости | Производит (`produces`) |
|---|---|---|---|---|---|---|
| `P5.1` | Qual-A | `packages/agentools` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `P1.1, P1.2, P1.3` | `qual.agentools_213_fuzzer_51m.v1` |
| `P5.2` | Qual-A/D | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P2.4, P3.3, P4.2, P4.3` | `qual.edufy_s01_s18_pg19.v1` |
| `P5.3` | Qual-C | `packages/billium-rust` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `P0.6, P3.4` | `qual.billium_shadow_rls_cutover.v1` |
| `P5.4` | Qual-D | `packages/loqum` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `P0.4, P1.3, P4.2` | `qual.loqum_livekit_1_20_rooms.v1` |
| `P5.5` | Qual-A/D | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P5.2` | `qual.edufy_load_a8_and_rubric_l4.v1` |
| `P5.6` | Release | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (xhigh, :ro)` + `Neon (high)` | `P0.8, P5.1, P5.2, P5.3, P5.4, P5.5` | `qual.edufy_program_release_signoff.v1` |
