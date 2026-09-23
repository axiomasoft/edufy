---
id: D241
date: 2026-09-13
status: accepted
item: P3.3
items: ['P3.3', 'P4']
supersedes: []
superseded_by: null
actor: 'gpt-5.6-sol/high'
---

## Решение

Владелец в текущей сессии явно согласовал и поручил выполнить дельту P3.3:
«сохранять канонический delivery_mode, добавить planned_teacher_id и room_id
для результатов замены, а conducted_by оставить исключительно P4».
Ответ владельца: «Да, согласовать и выполнить».

jrn_class_sessions сохраняет delivery_mode (onsite/remote). Материализация
резолвит его из календаря. planned_teacher_id uuid? → users хранит плановое
назначение (override сетки → учитель преподавания, затем точечная замена).
room_id uuid? → org_rooms хранит кабинет (сетка, затем изменение дня).
Обе ссылки nullable с RESTRICT при удалении: NULL означает отсутствие назначения,
а не потерю исторической ссылки. conducted_by остаётся фактом проведения в P4.
Поля held/cancelled защищены прежним planned-only write-путём.

Для завершения заявленных триггеров и соблюдения DAG в Files P3.3 включаются
SchoolOrg Contracts read-порт и DTO календаря/аудитории, его Infrastructure reader,
SchoolOrg-owned порт точечного пересчёта, provider binding/триггеры SchoolOrg и
Timetable, Timetable resources/events-registry.json. Это интеграционные носители
уже объявленного поведения; другие jrn_* таблицы и HTTP/UI не добавляются.
Снятие устаревших planned-строк при изменении календаря/переносе/удалении сетки
выполняется внутри Journal writer; held/cancelled не удаляются.

## Почему

P3.3 требует substituted и room_changed, но прежняя §3.3 не давала им
плановых полей; conducted_by исключён из P3.3 как факт. Канон §3.3 и инв.114
уже закрепляют delivery_mode, тогда как старое ТЗ требовало вывод без хранения.
D235 сохраняет Journal→Timetable и запрещает обратный импорт; для новых reads
SchoolOrg используется Contracts, Eloquent-модели за границу не передаются.

## Consequences

P4 получает готовую таблицу с плановым учителем/кабинетом, структурно её не
расширяет и пишет conducted_by только при фиксации факта. Исторические D36/D43
не переписываются; нормативная дельта внесена по якорям §3.3 и DP-02 §2.2.
