---
id: D90
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Соц-фасад: фаза кладёт колонку `sockit_group_ref` и линтер периметра инв. 89, активацию — не кладёт.** Автосоздание выключено (`clubs.soc_facade_auto_create = false`); создание группы SocKit, auto-join и лента — **P10** (`Social` — владелец адаптера пакета, правило карты «один owner-модуль на пакет»). `community_id` из доноров (`delta-schema-v2` §1.1 №5) в исполнение НЕ берётся: целевой носитель — `sockit_group_ref` (F-65). Гейт инв. 37 (`social_participation`) не смешивается с родительским: соц-консент гейтит только фасад, новых consent-типов 0

## Почему

DP-11 §0.2 «учебная сущность ≠ соц-фасад» + инв. 89 «строковая ссылка, запрет FK/embed-обращений к SocKit-таблицам из кода секций»; вердикт DP-11 сц.10 «новых consent-типов 0». RAG:— (repo-grounded: `findings/P7-canon-wd2-clubs-recon.md` §A.2/§D.1/§G.6)
