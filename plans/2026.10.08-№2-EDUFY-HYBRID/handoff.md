# Передача разработки Grok Bot — 2026-10-09

Текущая инструкция: [grok/README.md](grok/README.md). Ветка
`feat/edufy-hybrid-2026-10-08`, исходный сохранённый код `1362f225`.
В этой передаче Codex меняет только план/контекст/ignore и удаляет obsolete
артефакты; implementation не выполнялась. Grok реализует, Codex проверяет.

## Что готово и что осталось

A1 done: 21 module owners, 15 profiles/56 roles, code/data ledger, ownership,
33 FOUNDATION obligations и resource budgets. Bounded runtime guards,
owner guards, builder-derived DI и native sourcefree output/fresh repeat
приняты ранее; это не whole-source/product bootstrap.

A2 incomplete: **0/15 source closures, 0/15 final accepted artifacts,
0/56 accepted pairs, 0/112 actual cold/cached boots**. Compiler family join/cache
и full source consumers WIP; real runner ещё synthetic/shortened. Controller
`REVIEWED_RELEASE=None`; actual cache/boots и PermissionLayer order pending.
A3–D4 ещё не выполнялись. Полная поэтапная детализация теперь в Grok pack.

Старые подробные reviews, в частности native review с pinned hash,
сохранены неизменёнными. Их raw links могут вести в очищенные historical
артефакты; для current execution используются retained inputs и новый P0.
Новый source gate/acceptance не выводить из исторического отчёта.

## Дальнейшие действия

1. P0: свежий locked toolchain/package snapshot и portable inputs; нет image
   на другой машине — reproducible build/новая byte acceptance, не fake digest.
2. A2.1: compiler + full actual stage/runner/direct-staged-reused source consumers.
3. A2.2: подготовить controller для независимого review Codex; author сам
   release pin не активирует. Пока ждёт review, закончить owner source A2.3.
4. A2.4–A2.5: 15 artifacts/56 pairs/112 real boots, A2 independent acceptance.
5. A3–A5 → B → C (точный порядок в 03-C) → D, в точках review.md передать Codex.

Каждая итерация имеет paths/steps/acceptance/rollback. Один iteration.md,
scoped tests, ordinary commit/push; никаких новых proof trees/scan copies.
Library/Tutoring — честные skeletons; SocKit остаётся actual production blocker.

## Очистка и сохранённые мысли

Тяжёлые tracked artifacts текущего плана и local storage/hybrid/hybrid-retained
очищены; фактические размеры — [cleanup](grok/cleanup.json). Необходимые
небольшие fixtures/locks/native records сохранены и hash-indexed:
[retained-inputs](grok/retained-inputs.json). Private images/packages не
выдаются за файлы репозитория. Старые local stages/package receipts отсутствуют.

Незавершённые ideas перенесены в [unfinished-notes](grok/unfinished-notes.md),
252 method boundary hints, 228 SQL guard sites и 30 registration attribution
hints сохранены в небольших plan JSON. Это unaccepted hints; сверять с source.
Полные исходные audits и canonical architecture manifests сохранены.

Git history не переписывалась: удаление из HEAD убирает giant trees у Grok,
но старые blobs остаются в истории. Force push/global Docker prune не делались.
Старые остановленные task builders — вне repository, их состояние не вход новой работы.
