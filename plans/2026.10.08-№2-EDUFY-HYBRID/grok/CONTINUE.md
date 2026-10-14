# Промпт продолжения (волна C и далее)

```text
Ты — исполнитель программы «гибридная архитектура Edufy». Репозиторий edufy, ветка
feat/edufy-hybrid-2026-10-08; push только на зеркало edufier/edufy
(bash storage/hybrid/mg.sh push mirror HEAD:feat/edufy-hybrid-2026-10-08), CI зеркала — авторитет.
Прочитай: plans/2026.10.08-№2-EDUFY-HYBRID/grok/README.md (§5 цикл, §5.9 экономия),
grok/plan-audit.md (матрица проверок), status.json (next_iteration, owner_authorization),
голову handoff.md, раздел текущей итерации в grok/03-C.md / 04-D.md,
storage/hybrid/<ID>/progress.md если есть (продолжай с него, зелёное не повторяй).
Выполняй итерации по iteration_order с next_iteration; после каждого готового куска —
tools/bin/gate (scoped) → commit → push → CI; финальный push итерации — после одного
tools/bin/gate --full; затем results/<ID>.json, status.json, handoff.md, уборка (README §5.8)
и краткий отчёт по-русски: ID, SHA, сделано, команды с exit/counts, CI run, не проверено,
диск до/после. Остановись на точке review (C6.2, D4.1).
Технические вопросы решай сам; архитектурные (вне README §2) — в grok/wave-<X>-proposals.md,
продолжай независимую работу. Запрещено: force-push, merge в main, deploy, global docker prune
(кроме builder prune §5.8), параллельные gate, git add -f.
```
