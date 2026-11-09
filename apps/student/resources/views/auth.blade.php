<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edufy · Вход ученика</title>
    @vite(['apps/student/resources/css/auth.css', 'apps/student/resources/js/auth.js'])
</head>
<body>
<main>
    <p class="eyebrow">EDUFY · УЧЕНИК</p>
    <h1>Войдите в учебное пространство</h1>
    <p id="auth-state" role="status" aria-live="polite">Проверяем сессию…</p>
    <form id="login-form">
        <label for="email">Электронная почта</label>
        <input id="email" name="email" type="email" autocomplete="username" required maxlength="254">
        <label for="password">Пароль</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required maxlength="4096">
        <button type="submit">Войти</button>
    </form>
    <button id="exchange" type="button" hidden>Подтвердить вход для пространства</button>
    <button id="logout" type="button" hidden>Выйти</button>
    <button id="retry" type="button" hidden>Проверить сессию</button>
    <p class="note">После входа здесь появится учебное пространство. Чат и урок пока недоступны.</p>
</main>
</body>
</html>
