# E17-repair-2 — Review (Composer 2.5 · default)

## Идентичность review

- Reviewer (назначение stages.json): **Composer 2.5 · default**
- Роль этой сессии: **review-only** (FINAL-VERIFICATION / карточка E17). Продукт, тесты, миграции, TenantSqlGuard, PHPStan baseline **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (ancestor of HEAD); ветка `feat/edufy-core`; dirty P16.12 + E17-repair + E17-repair-2 (`git status --short` = **121** строк).
- Evidence исполнителя: [E17-repair-2.md](E17-repair-2.md) + логи [E17-repair-2/](E17-repair-2/). Не переписывались [E17.md](E17.md) / [E17-review.md](E17-review.md).
- **Verdict review утверждений: FAIL** (частично confirmed, но Q02 красный, claimed Feature EXIT 0 ложен, held Arch недействителен).
- **Verdict этапа E17: FAIL acceptance** — остаётся **IN_PROGRESS**, **не VERIFIED**.
- Hosted CI: **NOT_RUN** (`gh pr list --head feat/edufy-core` не вернул PR; `gh` завершился ошибкой). F11 concurrency в этой сессии **NOT_RUN**.
- P9.2 / P13.3 не Done. REOPENED owners **не** снимались.
- Grok review-only на этом же repair-2 snapshot: **NOT_RUN** (есть только отчёт исполнителя). После Composer FAIL повторный review того же красного дерева E17 не закрывает.

## Isolation preflight (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `pwd` / HEAD | `/home/vostrikov/projects/edufy`; `git rev-parse HEAD` = `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| Producer | `git merge-base --is-ancestor 8af4a433d8dc184d9deaf2128570882c71b85e85 HEAD` → 0 | PASS |
| Docker | `edufy_app` / `edufy_pgsql` / `edufy_redis` **healthy** | PASS |
| PHP | 8.5.8 в контейнере | PASS |
| `pg_isready` | accepting connections | PASS |
| Exclusive `edufy_test` | `pg_stat_activity` non-idle **0** до Arch и до Feature-spot | PASS |
| Wrapper | `run-test-artisan.php tinker --execute`: `APP_ENV=testing`, `DB=edufy_test` | PASS |
| `migrate:status` | хвост миграций **Ran** (после Feature исполнителя; не cold Pending как в E17) | INFO |
| TenantSqlGuard vs HEAD | `git diff HEAD -- TenantSqlGuard.php` = **0 строк**. sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | PASS (не ослаблен) |

PHP в app-контейнере. Тесты: `docker compose exec -T app php scripts/test-artisan.php` **без** голого `--`.

## Утверждения исполнителя vs независимая проверка

| Утверждение | Источник | Reviewer | Итог |
|---|---|---|---|
| Feature 0 failed / 1 risky / 1347 passed (5273), 740.42s, seed **1789933750** | [E17-repair-2/suite-feature.txt](E17-repair-2/suite-feature.txt) — нет `FAILED`; Tests-строка совпадает | Held: HEAD/dirty совпали, полный Feature не перегонялся | **CONFIRMED counts**. Полный rerun не требовался |
| Feature **EXIT 0** | то же + `phpunit.xml` `failOnRisky="true"` | Spot `SourceContractsTest` в том же wrapper: **SPOT_EXIT 1**, 1 risky / 17 passed, seed **1789936103** | **FAIL claim**. 0 failed ≠ process-green |
| F-matrix 0 failed / 1 risky / 471 passed (1830), 122.98s, seed **1789935290**; 71 path | [E17-repair-2/f-matrix.txt](E17-repair-2/f-matrix.txt); `wc -l` [E17/f-matrix-files.txt](E17/f-matrix-files.txt) = 71 | Held log | **CONFIRMED counts** |
| Risky = SourceContractsTest «it derives ai_credit…» no assertions, E11 baseline | оба лога + `tests/Feature/Analytics/SourceContractsTest.php:33–47` (Mockery без `expect`) + [E11.md](E11.md) | — | **CONFIRMED**, не Major |
| Deptrac 0 / 0 / allowed **5739** | [E17-repair-2/deptrac.json](E17-repair-2/deptrac.json) Report | Independent: EXIT **0**, Violations 0, Uncovered 0, Allowed **5739** | **CONFIRMED**. vs E17-repair allowed 5736 — не violation-регрессия (`deptrac.yaml` снимает AiCore↔Journal / Billing→AiCore) |
| Pint remaining `tests/Feature/Timetable/TimetableWriterTest.php` | [E17-repair-2/pint.json](E17-repair-2/pint.json) | Independent RUNBOOK `--test --format=json`: EXIT **1**, тот же 1 файл | **CONFIRMED regression** vs E17-repair Pint 0 |
| PHPStan **3 errors** (FileErasureHandler:32, DigestJob:104, NotificationErasureHandler:52) | [E17-repair-2/phpstan.txt](E17-repair-2/phpstan.txt) | Independent `PAO_DISABLE=1 phpstan analyse --memory-limit=1G`: EXIT **1**, те же 3. `phpstan.neon` **без** baseline include | **CONFIRMED regression** vs E17-repair `[OK] No errors` |
| Unit/Arch repair-2 **не перегонялись** (held E17-repair Unit 27 / Arch 70) | E17-repair-2.md / промпт | Unit **не** гонялся. Arch **перегнан**: EXIT **1** | Held Arch **INVALID** на этом snapshot |
| plan-lint `--gate all` не выдумывать 0 ERROR | [E17-repair-2/plan-lint-gate-all.txt](E17-repair-2/plan-lint-gate-all.txt) уже 0 ERROR / 2 WARN | Independent EXIT **0**; stderr: 2 WARN P0 (L189 Semantic Next; L52/705 NEEDS CLARIFICATION) | **CONFIRMED** 0 ERROR / 2 WARN |

Независимые логи: [E17-repair-2-review/](E17-repair-2-review/).

## Target checks (reviewer)

| Проверка | Команда | Exit | Counts/seed | Итог |
|---|---|---:|---|---|
| Pint RUNBOOK `--test --format=json` | `docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | **1** | remaining: `tests/Feature/Timetable/TimetableWriterTest.php` | **FAIL** (Q02) |
| PHPStan max | `docker compose exec -T -e PAO_DISABLE=1 app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **1** | Found **3** errors | **FAIL** (Q02) |
| Deptrac strict | `docker compose exec -T app php vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --no-progress --formatter=json` | **0** | 0 / 0 / 5739 | PASS |
| plan-lint `--gate all` | `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD --gate all` | **0** | 0 ERROR / 2 WARN P0 | PASS (Q03) |
| Arch `--testsuite=Arch` | `php scripts/test-artisan.php --compact --no-tia --testsuite=Arch` | **1** | **1 failed** / 69 passed (1293), 23.42s, seed **1789935870** | **FAIL** (не held) |
| Feature spot | `… ClubVettingDriversTest.php AiCoreSchemaTest.php SourceContractsTest.php` | **1** | 1 risky, **17 passed** (54), 4.40s, seed **1789936103**; **0 failed** | counts PASS; process FAIL = risky |
| Feature full | — | — | held seed 1789933750 | held counts; EXIT 0 **не** held |
| Unit | — | — | E17-repair 27 passed, seed 1789927995 | **not recaptured** |
| Hosted CI | нет PR | — | — | **NOT_RUN** |
| F11 | — | — | — | **NOT_RUN** |

Arch failure: `Tests\Arch\TenantBypassTest > it allows tenancy bypass and raw se…` — 12 `whereRaw`/`orWhereRaw` вне allowlist (`tests/Arch/TenantBypassTest.php:51`). Лог: [E17-repair-2-review/suite-arch.txt](E17-repair-2-review/suite-arch.txt).

```
Modules/Clubs/src/Domain/Detectors/MinorWithoutParentApprovalDetector.php  (whereRaw + orWhereRaw; producer 8af4a43)
Modules/Clubs/src/Domain/Detectors/OverlappingScheduleDetector.php
Modules/Clubs/src/Domain/Detectors/SessionOnExcludedDayDetector.php
Modules/Notifications/src/Application/Notify.php                         (dirty: `data @> ?::jsonb`)
Modules/Notifications/src/Infrastructure/Erasure/NotificationErasureHandler.php  (dirty: `data <> ?::jsonb`)
```

Это не «зелёная точка»: Feature/F-matrix ушли в bound `whereRaw`, Arch запрещает сырой SQL вне двух Platform write sites. TenantSqlGuard при этом **не** расширялся.

## Корни (1–7)

### 1. TenantSqlGuard — не ослаблен

Строка 295 всё ещё `\b(or|union|with)\b|--|/*/'` (плюс named nullable-school OR на фиксированном списке таблиц — **HEAD**, не blanket allowlist). Diff vs HEAD: пусто.

Школьный SQL repair: conjunctive `where` / bound `?` / `?::jsonb`, не quotes. Примеры: `Notify.php` `data @> ?::jsonb`; `NotificationErasureHandler` `data <> ?::jsonb`; `JournalSubjectReader::resolveTerms` — четыре конъюнктивных прохода по grade, без `orWhere`.

Detectors/hold-readers: `DB::table`, не Eloquent platform `school_id IS NULL` — `HomeworkIntegrityScanAdapter`, `EloquentAiTaskCreditScan`, `MessengerRetentionHoldReader`, `ModerationRetentionHoldReader`. Clubs detectors тоже `DB::table`, но с `whereRaw`/`orWhereRaw` **в HEAD** (Arch).

### 2. ClubVetting fail-closed, не leftover TX mask

`SanctionGateAdapter::permitsFastTrack` / `TeachingSanctionReaderAdapter::hasNoActiveTeachingSanction`: при отсутствии blocking sanction **return false** (P7.2). Spot: 0 failed на `ClubVettingDriversTest`. `NamedStateMachine::transactional()` всегда `DB::transaction` (снят early-return при `transactionLevel() > 0`) — leftover TX mask убран, не подменён.

### 3. Schema `down()` без CASCADE

- Territories: `DROP CONSTRAINT IF EXISTS org_ministries_region_id_foreign`, затем `org_regions` / `org_countries`.
- Summaries/recommendations: digest FK (`jrn_parent_digest_latest_*_foreign`) до `dropIfExists`.
- `ai_tasks` down: входящие FK `mod_reports`, `msg_moderation_records`, `msg_held_messages`, `soc_post_meta`, `cnt_scripts`, `vid_storyboards`, `vid_generation_jobs` — `DROP CONSTRAINT IF EXISTS`, без `CASCADE`. Journal FK снимает `080700` раньше по reverse order.

### 4. AiTask delete в schema-тесте

`AiCoreSchemaTest.php:160`: PDO `DELETE FROM ai_tasks WHERE id = ?`. `TenantSqlWriteOwnerRegistry` не получил AiTask-delete named-edge. Spot включил schema-файл, 0 failed.

### 5. MembershipWritePath snapshot

Тест подогнан под writer (`stringField`), **не наоборот**: `ClubMembershipWriter.php` diff vs HEAD = **0**; тест 1 строка. Совпадает с `ClubMember::query()->whereKey($this->stringField(data: $subject, key: 'id'))->update($updates)`.

### 6. Platform minimum

`PlatformCoreTest::test_platform_minimum_is_validated_on_write_and_read`: PDO `UPDATE set_values SET value = ?::jsonb`, затем `app('cache.store')->flush()` — не `Cache::flush()` после смены array store. (Отдельный `Cache::flush()` на L60 — другой тест.)

### 7. Feature 0 failed ≠ Q02 PASS

Pint remaining + PHPStan 3 на erasure/digest — **регрессия относительно E17-repair**. Independent Arch FAIL. Q02 **не** зелёный.

## Findings

| Severity | Finding |
|---|---|
| **Blocker** | Q02 красный: Pint 1 файл + PHPStan 3 (`argument.type` / `binaryOp.invalid`). Нет baseline silencing — ошибки живые в коде (`array_unique` по `pluck()->all()`, `getRawOriginal('created_at').'|'`). |
| **Blocker** | Arch `TenantBypassTest` 1 failed / 12 whereRaw. Held E17-repair Arch 70 passed **нельзя** переносить: дерево после whereRaw-repair другое; Clubs hits есть уже в producer. |
| **Blocker** | E17 acceptance: hosted CI **NOT_RUN**; нет второго Grok review-only PASS; Composer review **FAIL**. VERIFIED запрещён. |
| **Major** | Claimed Feature EXIT 0 при 1 risky ложен относительно `failOnRisky=true` и reviewer spot EXIT 1. Counts 0 failed при этом читаются. |
| **Minor** | [E17-repair-2.md](E17-repair-2.md) не фиксирует Pint/PHPStan/F-matrix seed 1789935290/Arch-held; факты в логах и NEXT-SESSION. |
| Nit | Deptrac allowed 5736→5739 при 0 violations — не регрессия. Risky SourceContractsTest — E11 baseline. |

## Что confirmed / held / регрессия

**Confirmed:** Feature/F-matrix **counts** (0 failed, 1 risky E11); TenantSqlGuard не ослаблен; ClubVetting fail-closed + FSM savepoint; schema down без CASCADE; PDO AiTask delete; membership snapshot=writer; platform minimum PDO+`cache.store`; Deptrac 0/0/5739; plan-lint 0 ERROR / 2 WARN; Pint remaining TimetableWriterTest; PHPStan 3.

**Held:** полный Feature (counts only); Unit 27 (E17-repair, не recapture); F11; hosted CI NOT_RUN.

**Регрессия vs E17-repair:** Pint 0→1; PHPStan OK→3; Arch 70 passed → **1 failed** (independent). Feature 47 failed → 0 failed **counts** — прогресс, но не закрытие Q02/E17.

## Правки reviewer

Только audit evidence + handoff (`progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`, этот файл, логи под `E17-repair-2-review/`). Продукт/тесты/guard/baseline **нет**. Коммита нет.
