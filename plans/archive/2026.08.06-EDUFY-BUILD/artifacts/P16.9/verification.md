# P16.9 — verification

## Реализация

Files registry получил generic `NamedFileReference`: Contingent регистрирует только строки `EnrollmentOrder(file_id)` через closure владельца, поэтому Files не импортирует чужую модель. `MorphlessFkDetector` теперь сопоставляет named FK с ожидаемыми type/id/file и сообщает оба NULL, частичную и несовпадающую morph-связь. `RegisterOrder` создаёт UUID заранее и в одной транзакции сначала вызывает существующий `AttachFile`, затем сохраняет приказ; ошибка прикрепления откатывает создание приказа.

Переиспользовано: `AttachFile`, tenant-scoped `File`, `AttachableRegistry`, существующие модели/factories и test-artisan guard. Новое: DTO reference, owner resolver и четыре D06 assertions. DDL, allowlist, suppressions и baseline не менялись.

## Проверки

| Command | Exit | Result |
|:--|:--:|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | testing DB has all migrations; preflight succeeded. |
| focused detector + documents tests | 0 | 5 passed, 22 assertions. |
| `tests/Feature/Files` | 0 | 8 passed, 57 assertions. |
| `tests/Feature/Contingent/Documents` | 0 | 18 passed, 177 assertions. |
| changed-path Pint test | 0 | no formatting violation. |
| changed-path PHPStan | 1 | only two pre-existing `ContingentServiceProvider` return-type diagnostics at lines 115/118, outside the new resolver; no new P16.9 diagnostic. |
| strict Deptrac JSON | 1 | inherited project baseline remains red; no dependency rule/configuration changed. |
| `git diff --check` | 0 | clean. |
| `bash scripts/check-carry-forward.sh` | 0 | no missing canon file. |

The full strict PHPStan run was also executed with JSON output; it remains project-red. Its changed-path follow-up isolates the two prior provider diagnostics above.

## Commit and result digests

Commit: `fix(files): validate named file references` (the closure journal binds the resulting revision).

- `NamedFileReference.php`: `f42143696c5b88b4e3338e7ebcd256c3bfaa19fa0681879a6c399d97a23c8741`
- `AttachableRegistry.php`: `03040e5bd6c3f7754262b92717e9aca7ee19c22ea6ad913b144745e4e6513c4b`
- `AttachableRegistryImpl.php`: `ba5e255f876f4e39f67a7232a2508bd7f4f170b10ce495ca710634aa0abd7257`
- `MorphlessFkDetector.php`: `c5e0741bb629d372c92a4bcf9d3b37619c3fe52349ac2b6be2bf2e0f48790083`
- `RegisterOrder.php`: `2f58ef02bd86fea17f2436e0590c028e76fa00cf802db7ebf02dcae193d833e1`
- `ContingentServiceProvider.php`: `2f7966f19681286f291539d3fbe4674636af2b60d69a8614f11bb7ed4804bb74`
