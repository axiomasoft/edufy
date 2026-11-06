const form = document.querySelector('#login-form');
const status = document.querySelector('#auth-state');
const exchange = document.querySelector('#exchange');
const logout = document.querySelector('#logout');
const retry = document.querySelector('#retry');
let csrf = null;
let busy = false;

function display(state, confirmed = false) {
    const messages = {
        authenticated: confirmed ? 'Вход подтверждён. Учебное пространство готовится.' : 'Вы вошли. Подтвердите вход для пространства.',
        expired: 'Сессия завершена. Войдите снова.',
        denied: 'Вход не подтверждён. Проверьте данные или повторите вход.',
        unavailable: 'Проверка входа недоступна. Попробуйте позже.',
    };
    status.textContent = messages[state] || messages.unavailable;
    exchange.hidden = state !== 'authenticated';
    logout.hidden = !['authenticated', 'unavailable'].includes(state);
    retry.hidden = state !== 'unavailable';
    form.hidden = state === 'authenticated';
}

async function request(path, method = 'GET', body) {
    try {
        const response = await fetch(path, {
            method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: { Accept: 'application/json', ...(method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf || '' } : {}) },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
        return await response.json();
    } catch {
        return { state: 'unavailable' };
    }
}

async function token() {
    const reply = await request('/identity/csrf');
    csrf = typeof reply.csrf_token === 'string' ? reply.csrf_token : null;
    return csrf !== null;
}

async function action(run) {
    if (busy) return;
    busy = true;
    document.querySelectorAll('button').forEach((button) => { button.disabled = true; });
    try { await run(); } finally {
        busy = false;
        document.querySelectorAll('button').forEach((button) => { button.disabled = false; });
    }
}

form.addEventListener('submit', (event) => {
    event.preventDefault();
    action(async () => {
        if (!(await token())) return display('unavailable');
        const password = form.elements.password.value;
        const reply = await request('/identity/login', 'POST', { email: form.elements.email.value, password });
        form.elements.password.value = '';
        csrf = null;
        display(reply.state);
    });
});
exchange.addEventListener('click', () => action(async () => {
    if (!(await token())) return display('unavailable');
    const reply = await request('/student-api/v1/auth/community/exchange', 'POST');
    display(reply.state, reply.state === 'authenticated');
}));
logout.addEventListener('click', () => action(async () => {
    if (!(await token())) return display('unavailable');
    const reply = await request('/identity/logout', 'POST');
    csrf = null;
    display(reply.state);
}));
retry.addEventListener('click', () => action(async () => display((await request('/identity/session')).state)));
action(async () => display((await request('/identity/session')).state));
