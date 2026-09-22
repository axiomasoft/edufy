# P16.11 — verification

Дата: 2026-09-22
Run ID: `d3717dc0a55513a53a2c20a4e019312d0940f34765e021f90be432e3d99e0e34`

## Итог

GREEN по собственному scope A03. Единственный владелец `ParentLink` и `Consent` —
Identity; Contingent использует `Identity\Contracts\ParentRelationshipReader` и не
объявляет собственные модели, фабрики или миграции этих таблиц.

Продуктовый repair уже находился в committed ancestor
`8af4a433d8dc184d9deaf2128570882c71b85e85` (`fix(e16): downstream suites, PHP 8.4 в
тестах и срез edufy-core`). Текущий HEAD при проверке —
`662071aa0a983bc13a7a9f0a46b9fe6ff7451be1`; `git merge-base --is-ancestor` вернул 0.
Этот run добавил отдельную регрессию ownership и восстановил lifecycle evidence,
не переписывая уже готовый repair.

## Сохранность исходного worktree

До product write зафиксирован грязный worktree со значительным чужим объёмом P13/P14.
Пересечение со scope P16.11 ограничено уже существующими правками:

- `Modules/Identity/src/Application/Consents/AppendOnlyConsentService.php` —
  `c6a1f53745e2080aaa37e650c5ae3ccd8dc929957f477feb3cff4d884fe83629`;
- `Modules/Identity/src/Contracts/ConsentRequest.php` —
  `75de8b56574357aa107953143b56280f27e6fc8a438b8078e3c0e5187a2c8e12`;
- `Modules/Identity/src/Contracts/ConsentService.php` —
  `a6dffac4215924ce7943e3d1e0ecd500033f108efd04f0a027cc7679e3fe8f6d`.

Их combined binary diff SHA-256:
`8c59f8da1a7b5137eeb7dd51f186cf7123ca26d08165233f5a74401314504646`.
P16.11 эти файлы не менял и не stage'ил. Остальные чужие пути также сохранены.

## Product evidence

Commit `8af4a43`:

- удалил `Contingent\Domain\Models\ParentLink` и `Consent`;
- удалил обе Contingent-фабрики;
- перенёс обе миграции в Identity с `R100`, сохранив basenames
  `2026_09_13_020101_create_idt_parent_links_table` и
  `2026_09_13_020102_create_idt_consents_table`;
- добавил Identity-фабрики, согласованные casts и `newFactory()`;
- зарегистрировал `ParentLink`/`Consent` в contour `identity`; Contingent lifecycle
  больше не заявляет их своими.

SHA-256 текущих owner-файлов:

| Файл | SHA-256 |
|:--|:--|
| `Modules/Identity/src/Domain/Models/ParentLink.php` | `3dc256b3470f1cffbe20a8a7b22ce6e04ec8ef119e25732d4d41d12395b807c4` |
| `Modules/Identity/src/Domain/Models/Consent.php` | `056b7c8dceb087ca92896552dcbd18ce106898dd709875b6c13ed95962c513af` |
| `Modules/Identity/database/factories/ParentLinkFactory.php` | `54dbfe4290514c628b934c9b0cfc9bc10fa07b6cd1baa310a791076c063a1efd` |
| `Modules/Identity/database/factories/ConsentFactory.php` | `d6bc37937d313597aa04b5de7052a6e8d17b46c9a4e38df34e094b4b41cc0a88` |
| `Modules/Identity/database/migrations/2026_09_13_020101_create_idt_parent_links_table.php` | `a3a6c20b00be5dd1ae99dbd455ddb0a807c20a10e94b2bca4df5c9ad2a1716fe` |
| `Modules/Identity/database/migrations/2026_09_13_020102_create_idt_consents_table.php` | `a576c4de64c835438ae0e75604ff36fdb96fa6e02d483f0e170baec8db3cb673` |
| `tests/Feature/Identity/ParentConsentOwnershipTest.php` | `42eff0aa910d119ffcbf210432f24ca890579b9b99086b146debaa532f0fb917` |

## Isolation и DDL

Docker-mode доказан `docker compose ps`: `app` и `pgsql` healthy.
`pg_isready` вернул 0; запрос `pg_database` вернул `1` для `edufy_test`.
`scripts/run-test-artisan.php migrate:status` подтвердил фактические
`APP_ENV=testing`, БД с суффиксом `_test`, isolated storage и отсутствие config cache.

Guarded rollback→apply только двух owner-миграций:

1. `migrate:rollback --path=<020101> --path=<020102> --force` — exit 0;
2. `migrate --path=<020101> --path=<020102> --force` — exit 0;
3. `migrate:status` — обе исходные migration names существуют ровно один раз и имеют
   статус `Ran` (batch 2).

Ни dev, ни prod БД не открывались и не изменялись.

## Validation

| Проверка | Exit | Результат |
|:--|:--:|:--|
| `php scripts/test-artisan.php --compact tests/Feature/Identity tests/Feature/Contingent Modules/Identity/tests/Feature` до новой регрессии | 0 | 165 passed, 1051 assertions |
| `php scripts/test-artisan.php --compact tests/Feature/Identity/ParentConsentOwnershipTest.php` | 0 | 2 passed, 11 assertions |
| тот же полный targeted family после DDL round-trip | 0 | 167 passed, 1062 assertions |
| `vendor/bin/pint --test --format=json tests/Feature/Identity/ParentConsentOwnershipTest.php` | 0 | files=[] |
| `vendor/bin/phpstan analyse --no-progress --error-format=json` | 1 | inherited: 91 file errors / 23 files; 0 файлов Identity, Contingent или P16.11 |
| `vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 1 | inherited: 13 violations / 4 files; 0 файлов Identity, Contingent или P16.11 |
| `bash scripts/check-carry-forward.sh` | 0 | GREEN: MISSING 0; 156 manifest entries retained |
| scoped whitespace / `git diff --check` for P16.11 files | 0 | GREEN |

PHPStan/Deptrac RED не объявлены GREEN и не подавлены. Они вне изменённого owner scope;
строгий общий ноль принадлежит P16.12/P16.13/P16.16. Новых необъяснённых диагностик
P16.11 нет. Общий `git diff --check` остаётся RED только на уже существующем trailing
whitespace в чужих P13/P9 verification-файлах; P16.11 их не меняет.

## Review

Full review выполнен по owner boundary, совместимости upgrade/fresh, data integrity,
lifecycle registration и regression reachability. Blocker/Major/Minor findings нет.
Сохранение basename делает upgrade no-op для уже применённых строк Laravel migration
repository; fresh installation загружает те же DDL-файлы из Identity. Контрактные
потребители Contingent разрешаются через Identity provider. Отрицательные multi-school,
consent, parent relationship и onboarding сценарии входят в зелёный targeted family.

## Остаток

Остаток P16.11 отсутствует. Общие статические ошибки остаются у объявленных владельцев
P16.12/P16.13/P16.16; чужой dirty worktree не является частью результата этого item.
