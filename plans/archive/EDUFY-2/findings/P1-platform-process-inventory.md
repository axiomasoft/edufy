---
type: findings
plan: EDUFY-2
item: P1.1
created: 2026-07-11
queries:
  - "Процессы жизненного цикла ученика в электронных журналах/дневниках: зачисление, отчисление, перевод в другую школу, перевод в другой класс, смена города, академический отпуск, экстернат, повторный год обучения, семейное обучение, летний перевод. Дневник.ру / МЭШ / РЭШ / Сетевой город"
  - "Student lifecycle processes in school SIS/LMS platforms PowerSchool, Infinite Campus, Canvas, Moodle, ClassDojo: enrollment, withdrawal, transfer, mid-year enrollment, academic leave, homeschooling, grade retention, class/section formation, teacher assignment"
status: complete
---

# P1.1 — Инвентарь процессов реальных ЭЖД/LMS-платформ

## Summary

RU-платформы (Дневник.ру, МЭШ, РЭШ) в открытой документации явно НЕ раскрывают
детальный жизненный цикл контингента — это живёт в региональных ГИС
«Контингент», к которым они интегрируются как витрины. Единственная
RU-платформа с явно задокументированным «движением учащихся» (зачисление,
выбытие, перевод, академотпуск) — **Сетевой город. Образование**, как модуль
региональной ГИС. Международные SIS (PowerSchool, Infinite Campus) моделируют
жизненный цикл формально — через enrollment-записи с entry/exit-кодами
(RAG:✅); LMS-слой (Canvas, Moodle) и классово-коммуникационная платформа
(ClassDojo) НЕ несут статус контингента — только отражают состояние,
пришедшее из SIS. Ключевой вывод для Edufy: multi-school membership (§A) и
секции-first-class (§A т.4) НЕ имеют прямого аналога ни в одной из
исследованных платформ как явная фича — везде студент/учитель = 1
организация в момент времени; ClassDojo — единственный частичный донор
паттерна «студент в N классах одновременно» (но внутри одной школы, не
multi-org). ≥3 процесса из ТЗ v2 явно не покрыты (академотпуск, экстернат,
семейное обучение, повторный год, multi-school membership, approval-workflow
переходов) — детали ниже.

## Инвентарь процессов

| # | Процесс | Платформы-носители | Роли | Edge-cases | Покрыт ТЗ v2 |
|:-:|:--|:--|:--|:--|:--|
| 1 | Зачисление в школу (первичное) | СГО, Дневник.ру, PowerSchool, Infinite Campus | админ/registrar | середина года, перевод из другого региона | частично — M0 «Онбординг школы» (DP-01) покрывает создание аккаунтов, но не формальный «приказ о зачислении» с кодом основания |
| 2 | Отчисление/выбытие | СГО («выбытие»), PowerSchool (exit code), Infinite Campus, ClassDojo (Remove from school / Graduate) | админ | «не удалось найти» (unknown destination), выпуск (graduate) как отдельный код | частично — членство класса FSM close (DP-01 §2.1) есть, явного статуса «отчислен» с основанием/приказом нет |
| 3 | Перевод в другую школу (в т.ч. смена города) | СГО (через региональную АИС «Контингент»), PowerSchool (пара end/start enrollment с transfer-кодами), Infinite Campus (R02/E02) | админ школы-донора + школы-приёмника | одновременное членство в обеих школах на переходный период | нет — ядро §A (multi-school), решает P2 |
| 4 | Перевод в другой класс/секцию внутри школы | СГО, PowerSchool, Infinite Campus (schedule change), Canvas (move between sections), ClassDojo | админ, учитель | сохранение истории оценок/посещаемости за прежним классом | да — DP-01 §2.1, membership класса FSM close+open с исторической целостностью (Must) |
| 5 | Академический отпуск | СГО (прямая формулировка «оформление академических отпусков» в описании модуля) | админ | срок отпуска, продление, досрочное возвращение | нет |
| 6 | Экстернат | нет прямой публичной фиксации ни у одной платформы; гипотеза по методичкам региональных АИС «Движение учащихся — особенности» (СГО) [UNVERIFIED] | админ | экзамены экстерном без посещения | нет |
| 7 | Семейное обучение | гипотеза по методичкам СГО [UNVERIFIED]; PowerSchool/Infinite Campus — отдельный exit/entry-код «transfer to/from home school» (IC: R20) (RAG:✅) | родитель, админ | периодическая аттестация при возврате в школу | нет |
| 8 | Повторный год обучения (grade retention) | PowerSchool, Infinite Campus — grade level не инкрементируется в новой enrollment-записи (RAG:✅) | админ, классрук | новый учебный план на тот же класс | нет |
| 9 | Летний/межгодовой перевод (переход на новый учебный год) | PowerSchool, Infinite Campus (entry code «first enrollment of year» vs re-enrollment) (RAG:✅) | админ | сохранение непрерывности enrollment для отчётности | частично — учебные периоды/календарь Must (as-is + DP-02), но явного «летнего перевода» как отдельного процесса нет |
| 10 | Формирование классов (административный процесс) | все SIS-платформы (СГО, PowerSchool, Infinite Campus, Дневник.ру) | админ | подгруппы (иностранный язык, 2 учителя) | да — M1 Must (as-is + DP-02, включая подгруппы D-3/D-4) |
| 11 | Назначение учителей (нагрузка предмет×класс, классное руководство) | PowerSchool, Infinite Campus (scheduling/schedule builder), Canvas (People/+People) | админ | замена/временная передача при болезни | да — M1/M2 Must (`homeroom_staff_id`, `hours_per_week`, DP-02) |
| 12 | Учебные периоды/годовой календарь (terms) | Canvas (term→course→section вложенность дат), PowerSchool | админ | праздники/каникулы, перенос учебного дня | да — M1 Must (as-is + DP-02) |
| 13 | Смена формы обучения (очная/заочная/дистант) | нет прямой публичной документации у исследованных платформ; косвенно — статусные поля «home school» у PowerSchool/IC как частный случай [UNVERIFIED] | админ | сохранение зачисления при смене формы | нет |
| 14 | Восстановление после отчисления/выбытия (readmission) | Infinite Campus — код R06 «mid-year re-enrollment after drop» (RAG:✅) | админ | отличение continuous enrollment от прерванного для отчётности | нет — есть только слияние дублей аккаунтов (DP-01 D-C), это другой механизм |
| 15 | Одновременное членство в нескольких классах/группах (не multi-school, а intra-school) | ClassDojo — студент явно может состоять в N классов одновременно, находясь в едином Directory школы (RAG:✅) | учитель, админ | удаление из одного класса не удаляет из Directory/других классов | частично — секции/кружки как отдельная сущность не first-class в текущей схеме v2 (§A т.4), ClassDojo — ближайший донор паттерна |
| 16 | Multi-school membership ученика/учителя одновременно | не найдено явного аналога ни в одной исследованной платформе; K-12 SIS архитектурно моделируют «студент = 1 организация в момент времени» (RAG:✅ по PowerSchool/Infinite Campus doc-модели) | ученик, учитель, родитель | — | нет — ядро §A/D5, предмет P2; см. также `P1-multi-school-membership.md` |
| 17 | Approval-workflow административного перехода (teacher/secretary → principal → central processing) | Infinite Campus — задокументирован кейс CCSD Withdrawal application (RAG:✅) | учитель/секретарь, директор, центральный админ | эскалация при отсутствии подтверждения | нет — коррекция оценок в v2 append-only-аудируема (DP-03 D-1), но многошаговый approval именно для переходов контингента не спроектирован |
| 18 | Cross-listing/объединение секций одного курса (Canvas) | Canvas — merge нескольких SIS-секций в master-курс с сохранением раздельных enrollment-списков (RAG:✅) | админ/registrar | совмещённая лекция (2 класса, 1 кабинет) — частичный аналог | частично — «Совмещённая лекция» уже как capability-кандидат в CAPABILITY_MAP (M2, Should/Could, DP-02) |

## Sources

1. https://mouo_karm.zabedu.ru/?page_id=2860 — 2026-07-11 — модуль «Сетевой город» в составе региональной ГИС, движение учащихся (зачисление/выбытие/перевод/академотпуск)
2. https://support.dnevnik.ru/ — 2026-07-11 — Дневник.ру: зачисление в образовательные организации, интеграция с региональными/федеральными ИС
3. https://mes.ru/rus/about/ — 2026-07-11 — МЭШ: профиль платформы (учебные материалы, журнал), «Вакантные места для приема (перевода)» — информационная, не операционная функция
4. https://sch1360v.mskobr.ru/attach_files/upload_users_files/621c5588a9406.pdf — 2026-07-11 — типовое «Положение о порядке перевода, отчисления и восстановления» школы Москвы — правовой акт, не функция МЭШ
5. https://school1sov.gosuslugi.ru/netcat_files/30/1986/Instruktsiya_RESh.pdf — 2026-07-11 — РЭШ: пользовательская инструкция, регистрация/выбор ОО и класса, дневник/расписание — юридического зачисления/перевода нет
6. https://telecomdom.com/dlya-shkoly/rossiyskaya-elektronnaya-shkola-instruktsiya/ — 2026-07-11 — обзорная инструкция РЭШ
7. https://www.powerschool.com/products/student-information/ — 2026-07-11 — PowerSchool SIS: enrollment records, entry/exit codes
8. https://support.powerschool.com/help/sms/843/SchoolUser/Content/Topics/Enrollment.htm — 2026-07-11 — PowerSchool Help: Enrollment
9. https://cdnsm5-ss11.sharpschool.com/UserFiles/Servers/Server_153000/File/District/PowerSchool/PowerSchool%20SIS%20IPT%20WORKBOOK.pdf — 2026-07-11 — PowerSchool SIS Initial Product Training (коды, workflow)
10. https://columbus.atlassian.net/wiki/spaces/SC/pages/133234960/Processing+a+Withdrawal — 2026-07-11 — Infinite Campus: withdrawal processing workflow (CCSDAS)
11. https://webapp-strapi-paas-prod-nde-001.azurewebsites.net/uploads/NDE_Guidance_Memo20_07_978eb2051c.pdf — 2026-07-11 — гос. рекомендации по withdrawal date/статусам (US state guidance)
12. https://kb.infinitecampus.com/help/2754b3a — 2026-07-11 — Infinite Campus Knowledge Base (enrollment codes)
13. https://www.education.ky.gov/districts/tech/sis/Documents/IC_CustomRpt_EnrollmentEndStatus.pdf — 2026-07-11 — Infinite Campus: Enrollment End Status Validation (коды E01/E02/R02/R06/R20/W30)
14. https://community.instructure.com/en/kb/articles/387096-terms-courses-and-section-enrollments — 2026-07-11 — Canvas: Terms, Courses, and Section Enrollments
15. https://help.ohio.edu/TDClient/30/Portal/KB/PrintArticle?ID=1327 — 2026-07-11 — Canvas: cross-listing секций в master-курс
16. https://www.youtube.com/watch?v=MZZmmZGq0cM — 2026-07-11 — ClassDojo: добавление/удаление студентов из класса (Directory-модель, N классов на студента)

## Дедуп с наследием

`20_research/EDUFY-Deep-Research-v2-Full.md` не содержит инвентаря процессов
реальных ЭЖД/LMS-платформ (файл посвящён AI-контенту/knowledge base/adaptive
learning) — пересечений для дедупа не найдено, весь инвентарь выше — новый
материал.
