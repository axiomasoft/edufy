# Проверка уточнённого остатка — D245, 2026-09-15

## Результат

128 items / 17 фаз. Добавлены 16 отдельных работ P16: **26 открытых находок имеют
единственного владельца, 0 пропусков, 0 дублей**. Восемь закрытых находок не назначены
повторно. P7.1 остаётся In progress; готовые carriers переиспользуются. Ремонты
поставлены перед фактическими потребителями; независимые ветки имеют ready items.

Изменены только файлы внутри этого плана. Незакоммиченные продуктовые изменения,
git index, исторические спецификации и поля результатов P0–P6 сохранены. Старый
journal — неизменённый префикс, добавлены только события design для subject plan.
Продуктовые попытки, миграции, тесты приложения и коммиты в этой сессии не запускались.

## Снимок до изменений

Сохранены HEAD, staged/unstaged binary diff, status и SHA-256 2374 файлов.
В этом каталоге находятся `before-worktree.tar.gz` (tracked + untracked),
`before-plan-snapshot.tar.gz` (весь план, включая ignored evidence),
`before-sha256.json`, `before-status.txt`, `before-staged.patch`,
`before-unstaged.patch`, `before-head.txt`; metadata и хеш архива — `backup.json`.
Первая копия дополнительно находится в `/tmp/edufy-plan-redesign-20260915T054338Z`.
Архивы не являются исполнительными входами и не подлежат форматированию.

## Проверки

| Проверка | Результат | Evidence |
|:--|:--|:--|
| Хеши итогов пакетов 1/2 | 49/49 текущих файлов совпадают; 17/17 evidence пакета 2 совпадают | package-evidence-check.json |
| Граф Inputs | 128 узлов / 813 связей, циклов и неизвестных узлов нет | dependency-check.json |
| Граф Inputs + Required Reads | 846 связей, циклов нет | dependency-check.json |
| Аннотации producer штатным парсером Task | Все 61 producer прочитаны отдельно, без потери второго/третьего входа в одной записи | producer-parser-check.json |
| Repo readiness | 128 карточек; 802 required paths; 21 модуль; 23 ownership regression cases; ошибок 0 | readiness-final.json |
| State/status/decisions/bundle | 128 state свежие; status и decisions свежие; P16.1 и P7.1 bundle byte-fresh | owned-view-check.json |
| Routing первого пакета | P16.1, solo, implementation/high, manual; batch admission ALLOW | owned-view-check.json |
| Read budget P16.1 | ready; admission/D2a/D2b PASS; 76534 оценочных токенов при лимите 100000; gaps 0 | P16.1-read-budget.json |
| Phase Assurance P16 | Валидный phase-assurance/v1, named seams, no live writes, direct-close-eligible | owned-view-check.json |
| Carry-forward | 156 файлов, MISSING 0, GREEN; прежние CHANGED не потеряны | carry-forward-final.txt |
| git diff --check | PASS | текущий diff |
| Продукт и история | Изменений вне плана 0; P0–P6 specs/results неизменны; journal prefix и index сохранены | preservation-check.json |
| Полный plan-lint | Было 5 ERROR / 2 WARN; осталось 4 ERROR / 2 WARN; новых ERROR 0 | plan-lint-before.json, plan-lint-final.json, plan-lint-final.txt |
| Handoff | Штатный handoff-recommendation-receipt/v1, точная команда P16.1 | delivery-receipt.json |

Повторить структурный DAG/finding check:

```bash
python3 plans/2026.08.06-EDUFY-BUILD/artifacts/remainder-design-2026-09-15/check-dependencies.py
python3 scripts/check-plan-readiness.py
bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD
```

В последней команде ожидаются четыре исходные ошибки ниже; exit остаётся 1.
Это не baseline-конфигурация и не suppression: линтер работает с неизменёнными правилами.

## Что осталось красным и кто владеет исправлением

P6.2/P6.3/P6.6/P6.7: Completion Notes не содержат напечатанных pre_mutation/pre_final
write-site кодов. Исторические события и результаты не переписывались, отсутствующая
проверка не объявляется исполненной задним числом. Владелец provenance — сопровождение
Task/плана; можно согласовать представление только с существующим доказательством,
а отсутствующий receipt должен остаться явно отсутствующим. Это не дефект новых
P16-контрактов и не назначение повторной реализации P6.
Два WARN относятся исторической P0 и также сохранены.

Текущий Task route adapter не имеет mapping для gpt-6-astra: capture завершился
ROUTE_LAUNCH_MISMATCH. Правила runtime не изменены, актуальная attestation не выдумана.
Дизайн записан отдельно от продуктовых попыток. Владелец mapping — пакет Task;
его изменение вне scope этой сессии. Handoff использует штатный parser для канонической
границы design-root-terminal и штатный delivery receipt; не заявляется успешный
WorkEstimate на неподтверждённом текущем route. Следующий запуск gpt-5.6-terra/high
поддерживается текущим Routing и должен получить собственный route receipt.

Продуктовый baseline пакета 2 остаётся прежним: 3 failed / 450 passed,
117 Deptrac violations / 80 uncovered, PHPStan 1835 сообщений. Ремонты и строгая
сходимость назначены P16; тесты продукта здесь повторно не исполнялись.

## Первый следующий пакет

P16.1: B01/B02/B03/B07/B08 — применимость периода/grade, ДЗ в итогах, полномочия
учителя, average_attempts, создание year/exam и ручной итог по шкале. B09 идёт
отдельно после исправления effective-day. Команда и обязательные входы — handoff.md,
phases/P16/P16.1.md и bundles/P16.1.json.
