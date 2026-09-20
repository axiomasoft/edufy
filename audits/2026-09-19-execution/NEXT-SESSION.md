# Следующая сессия (скопировать)

**Обязательное правило:** после **VERIFIED** (или IN_PROGRESS с передачей) каждого этапа исполнитель обновляет этот файл: модель, effort, reviewer (если есть) и **готовый промпт** для одного следующего этапа по умолчанию + кратко параллельные готовые этапы. То же дублируется в конце `evidence/<ID>.md` (раздел «Следующая сессия»). В [CONTINUATION.md](CONTINUATION.md) — ссылка сюда, без дублирования полного промпта.

**Review:** одна сессия reviewer по [RUNBOOK.md](RUNBOOK.md) («Review с доведением до PASS») — сам чинит acceptance в scope этапа и перегоняет target checks; не открывать отдельную fix-сессию у исполнителя после FAIL.

Источник моделей: [stages.json](stages.json) и карточки `stages/<ID>.md`.

Обновлено после: **E13c** VERIFIED; [evidence/E13c.md](evidence/E13c.md), [evidence/E13c-review.md](evidence/E13c-review.md).

---

## По умолчанию — E13d

| Поле | Значение |
|------|----------|
| Модель | **Grok 4.6** · high |
| Роль | Исполнитель |
| Reviewer после реализации | **Composer 2.5** · default (обязателен) |
| Зависимости | E13c, E03, E11, E12 — VERIFIED в progress |

### Промпт

```
Выполни этап E13d из audits/2026-09-19-execution/: прочитай progress.md, RUNBOOK.md, CONTINUATION.md,
stages/E13d.md. Зависимости должны быть VERIFIED. Один этап. Сохрани чужие изменения в worktree.
Перед DB-mutating тестами — isolation preflight для edufy_test.
Запиши evidence/E13d.md, evidence/E13d-review.md, обнови progress.md, CONTINUATION.md и NEXT-SESSION.md.
VERIFIED только после целевых проверок и review PASS при review_required.

Находки S03:remaining, S05, S08, S10, Q02:contracts-remaining; владелец P16.12 + Platform lifecycle.
Lifecycle inversion, nested discovery, CommunicationsRetentionGuard → Files contract, остальные границы.
Прочитать файлы из stages/E13d.md и соответствующие секции аудита.
```

---

## Параллельно

После E13d: **E14a** (Grok 4.6 · high, без reviewer). Независимые этапы с закрытыми deps не затронуты.
