# P15.3 — свод исходов и вердикт архивируемости

**HEAD (продукт):** `c607147c8937a054f8e063a50eef63dfbe9c70df`  
**D250:** snapshot-факты не подменяются. Suite/PHPStan/Pint/hosted CI **не** PASS.  
**D252:** владелец допустил архивацию **плана** (не продуктовый GREEN). 63 unlabeled CN закрытых items не дописываются; `L_archive` реестров = 0. P16.16/CI/D189/волны/G9/D235/D97 — Remaining преемника.

## Четыре счёта (якорь коммит `c607147`)

| Группа | N | закрыто правкой M | закрыто вердиктом K | остаток L | L_archive (D252) |
|:--|--:|--:|--:|--:|--:|
| 114 находок `canon-revision-audit.md` (§3 `01-audit-triage.md`) | 114 | 102 ✅ | 8 🟠 + 4 🟡 = 12 | **0** | **0** |
| класс A (`P0.15` outcomes) | 56 позиций / 60 строк (карточка P15.3 пишет «54» = D186; +2 D222 F-106/F-108) | см. outcomes A3–A5 | A1/A2 «не чиним / вне периметра» | **0** | **0** |
| класс B (`P15.1`) | 16 | 14 | 2 (D95, D97) | **0** | **0** |
| реестры расхождений D91/D102/D116/D129/D142/D152/D168/D181 (`P15.2`) | 94 | — | 94 строки сверки | 63 без метки H/W в CN | **0** |

Проверка 114: `python3` сниппет из `research/01-audit-triage.md` §2.1 → `114 114 Counter({'✅': 102, '🟠': 8, '🟡': 4})`.

**Вердикт терминальности плана:** допущен D252. Канон покрыт (четыре группы `L_archive=0`) и carry-forward GREEN. Продуктовый релиз **не** терминален.

## Гейт сохранности (финальный прогон фазы)

```
bash scripts/check-carry-forward.sh
всего в манифесте: 156 · OK 41 · CHANGED 13 · MOVED 99 · RENAMED 3 · MISSING 0
GREEN: ни один файл канона не потерян.
```

exit 0, **MISSING 0**. Повтор перед `git mv` — в Update Log этого файла.

## Status Board

Источник доски — генерируемый `status.md`. После journal архива owning tool пересобирает views. Правка доски руками запрещена.

## D250 / P16.16 (остаток релиза, не открытый item плана)

P16.16: 26/26 находок привязаны; Feature 4 failed / 1629 passed; PHPStan 37 dynamic; Pint 3 Government tests; hosted CI NOT_RUN на SHA. D252 переносит это в Remaining архивного handoff.

`bash scripts/plan-lint.sh` на полном дереве 2026-09-23: процесс CPU-bound >6 мин (~98%), убит по бюджету D252 п.4. **Не PASS.** Не выдавать за GREEN. Carry-forward повторён GREEN (MISSING 0) непосредственно перед `git mv`.

## Pending Work

Открытых items плана нет. Поимённый остаток преемника — `handoff.md` Remaining.

## Update Log

2026-09-23, P15.3, свод 114=102+12 · A 56/56 · B 16=14+2 · реестры 94 (CN L=63, L_archive=0 по D252); carry-forward MISSING 0; **план архивирован** в `plans/archive/2026.08.06-EDUFY-BUILD/`; ACTIVE `—`. plan-lint не PASS (убит >6 мин).
