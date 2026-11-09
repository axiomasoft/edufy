<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edufy · Учебное пространство ученика</title>
    @vite(['apps/student/resources/css/auth.css', 'apps/student/resources/js/auth.js'])
</head>
<body>
<main id="student-workspace" aria-labelledby="workspace-heading">
    <p class="eyebrow">EDUFY · УЧЕБНОЕ ПРОСТРАНСТВО</p>
    <h1 id="workspace-heading">Учебное пространство и продолжение сессии</h1>

    <section aria-labelledby="status-heading">
        <h2 id="status-heading">Состояние пространства</h2>
        <p id="auth-state" role="status" aria-live="polite">Требуется подтверждение входа для ИИ-пространства</p>
        <p id="context-state" role="status" aria-live="polite">Контекст не загружен</p>
        <p id="session-state" role="status" aria-live="polite">Сессия не выбрана</p>
        <p id="save-state" role="status" aria-live="polite">Черновик не сохранён</p>
        <p id="closure-state" role="status" aria-live="polite">Завершение не запрошено</p>
        <p id="handoff-state" role="status" aria-live="polite">Обращение к человеку не отправлено</p>
    </section>

    <section id="context-panel" aria-labelledby="context-heading">
        <h2 id="context-heading">Школа, предмет и тема</h2>
        <label for="school-select">Школа</label>
        <select id="school-select" name="school_id"></select>
        <label for="topic-select">Тема самоподготовки</label>
        <select id="topic-select" name="topic_id"></select>
        <button id="context-refresh" type="button">Обновить доступные темы</button>
        <div id="material-panel" aria-live="polite">
            <p id="material-status">Учебный материал проверяется владельцем Content</p>
        </div>
    </section>

    <section id="continuation-panel" aria-labelledby="continuation-heading">
        <h2 id="continuation-heading">Продолжение существующей сессии</h2>
        <button id="session-discover" type="button">Проверить активные и завершённые сессии</button>
        <ul id="session-list" aria-label="Список учебных сессий"></ul>
    </section>

    <section id="declaration-panel" aria-labelledby="declaration-heading">
        <h2 id="declaration-heading">Цель урока, режим помощи и контрольная точка</h2>
        <form id="learning-context-form">
            <label for="goal-input">Цель обучения</label>
            <input id="goal-input" name="goal" type="text" required maxlength="4000">

            <label for="mode-select">Режим педагогической помощи</label>
            <select id="mode-select" name="mode" required>
                <option value="explain">Объяснить понятие (explain)</option>
                <option value="guide">Провести по шагам (guide)</option>
                <option value="check">Проверить рассуждение (check)</option>
                <option value="practice">Подобрать практику (practice)</option>
            </select>

            <label for="checkpoint-input">Контрольная точка (декларация ученика)</label>
            <input id="checkpoint-input" name="checkpoint" type="text" maxlength="4000">

            <label for="next-step-input">Следующий шаг</label>
            <input id="next-step-input" name="next_step" type="text" maxlength="4000">

            <button id="start-session-btn" type="submit">Начать учебную сессию</button>
            <button id="save-context-btn" type="button">Сохранить цель и контрольную точку</button>
            <button id="reconcile-btn" type="button">Проверить сохранение</button>
            <button id="continue-terminal-btn" type="button" hidden>Продолжить тему в новой сессии</button>
        </form>
    </section>

    <section id="handoff-panel" aria-labelledby="handoff-heading">
        <h2 id="handoff-heading">Помощь человека без ИИ</h2>
        <form id="handoff-form">
            <label for="handoff-summary">Краткое описание затруднения</label>
            <input id="handoff-summary" name="problem_summary" type="text" maxlength="1000">
            <button id="request-handoff-btn" type="button">Запросить помощь учителя</button>
        </form>
    </section>
</main>
</body>
</html>
