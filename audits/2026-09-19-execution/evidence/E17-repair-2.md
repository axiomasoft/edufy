# E17-repair-2 — точечный Feature после E17-repair (не перезапись E00–E16)

## Идентичность

- Исполнитель: Cursor Agent **Grok 4.6** high
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (не менялся)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85`
- Dirty: P16.12 сохранён; E17-repair + этот слой. Не stash/reset.
- E17 **не VERIFIED**. Hosted CI **NOT_RUN**. P9.2 / P13.3 не Done.
- TenantSqlGuard **не** расширялся (нет blanket allowlist, нет PHPStan baseline).

## Семьи A–E

Закрыты в предыдущем продолжении той же dirty-ветки (hold-readers/`DB::table`, related-school, fail-closed sanctions, prescreen labels). Не перезаписывать E17.md.

## Семья F/G — PASS

`docker compose exec -T app php scripts/test-artisan.php --compact --no-tia` на шести путях.

| Проверка | Exit | Counts/seed | Итог |
|---|---:|---|---|
| F/G targeted | **0** | **57 passed**, 0 failed, seed **1789933602**, 72.48s | **PASS** |

Пути: `ContingentFoundationTest`, `MembershipWritePathContractTest`, `TimetableWriterTest`, `PlatformCoreTest`, `SettingsMigrationTest`, `AiCoreSchemaTest`.

### Правки (без CASCADE)

- `ResolveRecipients` отдаёт `list<string>` — assertion в ContingentFoundation на id, не `User`.
- Membership write-owner snapshot: фактическая строка `whereKey($this->stringField(...))`; writer не ломался под тест.
- Timetable long substitution: `CarbonImmutable::setTestNow('2026-09-13')` — дата прогона 2026-09-20 ломала «замена после начала сетки».
- Platform factories: активны `platform` + `region`/`country` (gov catalog / 130180); count уровней 9.
- Platform minimum: PDO-инъекция `?::jsonb` + flush **`cache.store`** (не `Cache::flush()` после `config(['cache.default' => 'array'])` — другой ArrayStore). Guard не ослаблялся.
- Territories `down()`: сначала `DROP CONSTRAINT IF EXISTS org_ministries_region_id_foreign`, потом `org_regions`.
- AiCore `down()`: digest FK на summaries/recommendations; входящие FK на `ai_tasks` (mod/msg/soc/cnt/vid) без `DROP CASCADE`.
- Schema-тест удаления `ai_tasks`: PDO `DELETE`, не Eloquent (write-guard named-edge).

Risky `SourceContractsTest` — baseline E11, не Major.

## Полный Feature — PASS (0 failed)

`docker compose exec -T app php scripts/test-artisan.php --compact --no-tia --testsuite=Feature`  
exclusive `edufy_test` = 0 на старте. Лог: [E17-repair-2/suite-feature.txt](E17-repair-2/suite-feature.txt).

| Проверка | Exit | Counts/seed | Итог |
|---|---:|---|---|
| Feature `--testsuite=Feature` | **0** | **0 failed**, 1 risky, **1347 passed** (5273), 740.42s, seed **1789933750** | **PASS** |

Risky: `Tests\Feature\Analytics\SourceContractsTest > it derives ai_credit…` — no assertions, baseline **E11**, не Major.

Сравнение с E17-repair: 47 failed / 1300 passed → 0 failed / 1347 passed.

E17 **не VERIFIED**: нужен Grok review-only + Composer review на том же snapshot; Hosted CI **NOT_RUN** (нет PR). P9.2 / P13.3 не Done.
