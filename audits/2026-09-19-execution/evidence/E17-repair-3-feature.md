# E17-repair-3-feature — полный Feature после clock-fix + F-matrix recapture

## Идентичность

- Исполнитель: Cursor Agent **Grok 4.6** high
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (не менялся)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85`
- Dirty: P16.12 + E17-repair слои + clock-fix + audit evidence (без новых product-правок в этой сессии)
- E17 **IN_PROGRESS**, **не VERIFIED**. Hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → пусто)
- REOPENED owners не снимались (E10, E13a–E13d, E14a–E14b, E15, E16)

## Isolation

Лог: [preflight.txt](E17-repair-3-feature/preflight.txt).

| Проверка | Факт | Итог |
|---|---|---|
| Docker / `pg_isready` | healthy / accepting | PASS |
| Exclusive `edufy_test` | non-idle **0** перед прогонами | PASS |
| Wrapper | `env=testing` `db=edufy_test` (handoff preflight) | PASS |
| TenantSqlGuard sha256 | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | **unchanged** |
| EnsureTaskPartitions sha256 | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` | held |
| AiCoreSchemaTest sha256 | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` | held |

Предыдущий IN FLIGHT прогон Feature был **прерван** (~279s, в логе не было `EXIT:`); exclusive=0, повторный полный прогон выполнен в этой сессии.

## Полный Feature (после clock-fix)

```sh
docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php --compact --no-tia --testsuite=Feature
```

Лог: [suite-feature.txt](E17-repair-3-feature/suite-feature.txt).

| Process exit | Failed | Risky | Passed | Assertions | Duration | Seed | Итог |
|---:|---:|---:|---:|---:|---:|---:|---|
| **1** | **0** | **1** | **1348** | 5275 | 718.26s | **1789977934** | **0 failed** (PASS по counts) |

Process exit **1**: `phpunit.xml` `failOnRisky=true` + baseline **E11** — `Tests\Feature\Analytics\SourceContractsTest` (risky, без assertion). Не маскировать как process-green.

Сравнение с handoff до clock-fix: было **18 failed** (все `ai_task_payloads` W38), seed **1789970960** — семья исчезла после `EnsureTaskPartitions` + Carbon `travelTo`.

## F-matrix (71 path)

Список: [E17/f-matrix-files.txt](E17/f-matrix-files.txt) (71 path).

```sh
docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php --compact --no-tia $(tr '\n' ' ' < audits/2026-09-19-execution/evidence/E17/f-matrix-files.txt)
```

Лог: [f-matrix.txt](E17-repair-3-feature/f-matrix.txt).

| Process exit | Failed | Risky | Passed | Assertions | Duration | Seed | Итог |
|---:|---:|---:|---:|---:|---:|---:|---|
| **1** | **0** | **1** | **471** | 1830 | 135.55s | **1789979226** | **0 failed** (recapture) |

Тот же risky `SourceContractsTest`; counts согласованы с held handoff (471 passed, 0 failed).

## E17 acceptance

- DoD Feature **0 failed**: **да** (risky E11 допустим).
- Guard **не** менялся.
- Следующий шаг: **review-only** Grok 4.6 high + Composer 2.5 на этом snapshot (HEAD + hashes выше); hosted CI остаётся **NOT_RUN** до PR.

## Следующая сессия

[../NEXT-SESSION.md](../NEXT-SESSION.md).
