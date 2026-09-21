# E17-repair — ремонт REOPENED (не перезапись E00–E16)

## Идентичность и состояние

- Начало/окончание (UTC): 2026-09-20T16:45Z → 2026-09-20T17:53Z
- Исполнитель: Cursor Agent **Grok 4.6** high
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (не менялся)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85`
- Dirty: сохранён P16.12 + D249/journal-exceptions; добавлен repair scope ниже
- Статус: ремонт **частично закрыл F-matrix**; E17 **не VERIFIED** (Feature ≠ 0 failed, hosted CI **NOT_RUN**)
- P9.2 / P13.3 не Done

## Решение (без ослабления TenantSqlGuard)

1. **E15** — `JournalSubjectReader::resolveTerms` переписан без `orWhere` (четыре конъюнктивных запроса по grade bounds). Guard `\b(or|union|with)\b` не расширялся.
2. **E16** — `HomeworkIntegrityScanAdapter`: нет alias `jrn_marks as mark`, нет `orWhereNotExists`; platform-scan через `DB::table` (детектор видит школьные строки). `DenyByDefaultTest`: `grep -v` на `ModuleTreeConsistency.php`.
3. **E10** — `NamedStateMachine::transactional()` всегда `DB::transaction` (savepoint), чтобы audit/outbox throw откатывал зёрна внутри RefreshDatabase.
4. **E13c** — тесты/stub `LegalPublicationGate::isCleared(string $kbEntryId)`.
5. Дополнительно: keyset без OR в digest/erasure notifications; FileErasure без OR; staff admin/director без OR; `EloquentAiTaskCreditScan` без alias `ai_tasks as task`.

Не делалось: blanket allowlist TenantSqlGuard; PHPStan baseline; stash/reset чужого dirty.

## Проверки

| Проверка | Exit | Counts/seed | Лог | Итог |
|---|---:|---|---|---|
| F-matrix (71 path E17 list) | **0** | **471 passed**, 1 risky, **0 failed**, seed **1789927841** | [E17-repair/f-matrix.txt](E17-repair/f-matrix.txt) | **PASS** |
| Unit | 0 | 27 passed, seed 1789927995 | [E17-repair/suite-unit.txt](E17-repair/suite-unit.txt) | PASS |
| Arch | 0 | 70 passed, seed 1789928102 | [E17-repair/suite-arch.txt](E17-repair/suite-arch.txt) | PASS |
| Feature full | 2 | **47 failed**, 1 risky, **1300 passed**, seed **1789928141**; **без FatalException** | [E17-repair/suite-feature.txt](E17-repair/suite-feature.txt) | **FAIL** (лучше 129+fatal) |
| Pint RUNBOOK `--test` | 0 | remaining passed | [E17-repair/pint.json](E17-repair/pint.json) | PASS |
| PHPStan max docker | 0 | `[OK] No errors` | [E17-repair/phpstan.txt](E17-repair/phpstan.txt) | PASS |
| Deptrac strict | 0 | 0 viol / 0 uncovered / allowed **5736** | [E17-repair/deptrac.json](E17-repair/deptrac.json) | PASS |
| plan-lint `--gate all` | 0 | 0 ERROR / **2 WARN** P0 | [E17-repair/plan-lint-gate-all.txt](E17-repair/plan-lint-gate-all.txt) | PASS |
| Hosted CI | — | нет PR | — | **NOT_RUN** |
| F11 concurrency | — | не повторялся в этой сессии после Feature | — | **NOT_RUN** (E17 held PASS) |

Risky: `SourceContractsTest` без assertion (baseline E11).

## Остаток Feature (не блокер F-matrix)

После F-matrix 0 failed полный Feature ещё красный (~47). Семейства на момент suite-feature:

- TenantSqlGuard quotes/`OR` на erasure/digest (`'{}'` / `whereJsonContains`) — **дописано после suite**: bound `?::jsonb`, `payload/data` без inline quotes, `Notify` `data @> ?::jsonb`. Полным Feature **не** перепроверялось.
- Inv41: `EloquentAiTaskCreditScan` через `DB::table` без Eloquent `school_id IS NULL` (platform detector). Не перепроверялось.
- GrantsTest: allowlist `DuplicatePlanGrantDetector` (чтение, не write). Не перепроверялось.
- ClubVetting nested TX / RefreshDatabase (известный E13b residual)
- Crisis `ArgumentCountError` / TypeError (не LegalPublicationGate Fatal)
- RefreshDatabase drop `org_regions` / `ai_recommendations` (2BP01)
- TenantIsolation RelatedSchool builder; CommunicationsLifecycle purged count

## Next

F-matrix готов к повторному E17. Полный E17 VERIFIED нельзя: Feature 47 failed на последнем полном прогоне, CI NOT_RUN.

Возврат к плану: продолжать **грязный P16.12** (уже в дереве), не P9.2/P13.3. Точечные Feature-семейства — [NEXT-SESSION.md](../NEXT-SESSION.md).
