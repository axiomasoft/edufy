# Продолжение на дешёвых моделях

Рабочий проект: `/home/vostrikov/projects/edufy`; ветка
`feat/edufy-hybrid-2026-10-08`. Начинай с `plans/ACTIVE.md`, актуальных
`status.json` и `handoff.md`. Последний checkpoint определяет фактическое
состояние; старые отчёты и счётчики не заменяют свежую проверку.

Скопируй в новую сессию этот промпт:

```text
Работай только /home/vostrikov/projects/edufy. Проверь pwd, Git root, status
и diff; сохрани несвязанные изменения. Insiders и Swiss Knife Man не читать
и не использовать. Продолжай активный гибридный план из plans/ACTIVE.md.

Сначала прочитай status.json, handoff.md и последний checkpoint, затем
execution/cheap-models/README.md и только промпты текущего batch. A1 уже
принят. Сохрани реализованную архитектурную основу и не переписывай её.
Identity/Files, школьные declarations/providers и literal callbacks проверены;
   точные bytes/FQN и Kernel48 сохраняй. Learning/Public/Admin имеют bounded
   seven-role проверки. Всё это не завершённый A2.

Используй дешёвых исполнителей с коротким свежим контекстом. Для сложного
кода допустим gpt-6.1-sol high; для механических задач после фиксации API —
gpt-6-luna high. Каждый author получает точные принадлежащие ему пути.
Общие bootstrap/runtime/kernel/manifests/Composer меняет один integrator.
Автор не является единственным итоговым reviewer своей реализации.

Ближайшая очередь:
1. Проверь результаты function/constant/literal-callback resolver и school checkpoint по
   текущему статусу; не запускай выполненные задачи повторно. Оставшиеся
   динамические container/callback/FSM/job операции требуют настоящих
   invocation mechanisms и независимого review. Не меняй pending на
   accepted по одному флагу, статической ссылке или fixture.
2. School: используй актуальный continuation prompt и operation ledger.
   Семь exact declaration exports и шесть restored bindings уже выполнены;
   продолжай небольшими группами фактических foreign operations и оставшейся
   source closure. Никаких копий
   бизнес-логики, blanket contract exports или отключения локальных правил.
3. Параллельно запускай непересекающиеся оставшиеся owner lanes из README.
   Library/Tutoring сохраняют skeleton. Production SocKit остаётся явным
   blocker; FakeSocialDriver не закрывает production критерий.
4. Проверь общий retention-reader factory provenance и включение
   specialized tenant SQL exemptions в composition trace. Это отдельные
   узкие common задачи с negative tests, не повод переписывать Kernel.
   Используй 00c-registry-provenance.md: amended detail требует отдельного
   review; lifecycle schema НЕ разрешает добавлять class/reader.
5. После полного source gate и всех owner fragments собери 15 физических
   деревьев. Проверь 56 compositions и 112 настоящих cold/cached boots.
   Materialization matrix сама по себе не является boot matrix.
6. После принятого A2 следуй зависимостям A3/A4/A5, B/C/D из README/плана.
   Перед меняющими данные тестами докажи изоляцию ресурсов. Проверяй реальные
   PostgreSQL роли/права, контракты, отказы и восстановление по риску фазы.

Каждый batch проходит detail → отдельный review → implementation →
независимый review → fixes → integration. Сохраняй точные команды, exit codes,
evidence hashes, ограничения и следующий шаг в папке плана. Проверенные
этапы коммить в рабочую ветку, push без force и проверяй remote hash.
Продолжай автоматически до критериев плана. Checkpoint не означает complete.
```

Полный набор отдельных заданий и зависимости: [README](README.md).
Промпт оркестратора всей оставшейся программы:
[coordinator-whole-program](prompts/coordinator-whole-program.md).
