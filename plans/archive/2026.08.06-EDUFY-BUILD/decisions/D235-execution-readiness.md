---
id: D235
date: 2026-09-12
status: accepted
item: ''
items: ['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'P8', 'P10', 'P15']
supersedes: ['D34', 'D36']
superseded_by: null
actor: 'Codex / GPT-6'
---

## Решение

По запросу владельца от 2026-09-12 выполнить аудит готовности плана, записать замечания
и исправить их в одной сессии. Носитель результатов —
`findings/execution-readiness-2026-09-12.md`; правила будущего исполнения — plan.md §2.
Исторические результаты P0/P1.1 сохраняются; это уточнение оставшегося дизайна.

1. У D34 сохраняется минимальный объём P3.1. Владелец edu_disciplines и idt_class_subjects —
   SchoolOrg, как потребитель предметного справочника и владелец преподавания. Остальные
   edu_/prg_/lib_ таблицы не добавляются. Placeholder в Files закрыт.
2. У D36 сохраняются создание jrn_class_sessions в P3.3, владелец Journal и защита held.
   Меняется направление контракта: `Timetable\Contracts\ClassSessionWriter` объявляет
   upsert planned/отмену; `Journal\Infrastructure\Timetable\ClassSessionWriter` реализует
   порт и вызывает собственный write-путь Journal. Binding принадлежит JournalServiceProvider.
   Journal Contracts остаётся поверхностью журнала для его разрешённых потребителей P4+.
   Timetable не импортирует Journal. Транзакция с outbox сохраняется, async не вводится.
3. P1.3 поставляет безопасные test/DDL entrypoints и статическую проверку владения записью
   (инв.122) до кода Platform. P1.4 создаёт set_scope_levels до set_values и audit_log;
   P1.5 создаёт ровно domain_event_outbox/domain_event_inbox, DLQ — status=dead в outbox.
   Типы/сети школ создаёт P2.1 до org_schools; школьные мероприятия с участниками и замыкание
   bootstrap-FK — P2.2 после users. Реестр scope активируется владельцами носителей по мере
   появления таблиц; фикстуры P1 не используют будущие модели школы.
4. Машинная карта владения отражает текущий нормативный текст и явно назначенные таблицы.
   Общие критерии моделей, партиций, исторических миграций, tenant isolation, scheduler,
   bounded queries и release-gates закреплены в plan.md §2 и читаются каждым исполнителем.
5. P4.4 создаёт jrn_absence_episodes. P6.2 создаёт idt_enrollment_orders и
   idt_education_documents в Contingent, а jrn_academic_debts/debt_attempts и
   jrn_gia_admissions/results — в Journal, по принятой схеме §3.18. Для потребителя
   Contingent порты GiaAdmission и StudentAcademicRecordReader объявлены в его Contracts;
   Journal реализует их и связывает через свой provider без обратного ребра DAG.
   Из Files убраны оставшиеся placeholders носителей; модели размещаются в Domain/Models.

## Почему

RAG:—: воспроизводимые ER-01…ER-13 в файле аудита. В частности, dependency graph
Journal→Timetable несовместим с прежним Timetable→Journal Contracts. Выбрана инверсия
зависимости через узкий порт. Альтернативы: добавить обратное ребро — цикл; переносить
материализацию в Journal — менять ответственность; async-событие — менять атомарность
и момент доступности сессий. Ни одна не нужна для исправления.

## Consequences

112 item ID сохраняются. Меняются только ещё не исполненные контракты и текущий канон
по конкретным якорям. D34/D36 заменены этой записью в описанных частях, их исходные тексты
не переписываются. Релизные и юридические решения владельца, запрет чужих package-правок,
периметр без API/UI и история закрытия P0 не отменяются. Готовность плана означает
разрешимые следующие шаги и явные гейты, а не гарантию отсутствия будущих дефектов.
