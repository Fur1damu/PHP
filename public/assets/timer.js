'use strict';

const timer = document.querySelector('[data-timer]');
const dialog = timer.querySelector('[data-activity]');
const heading = timer.querySelector('[data-timer-title]');
const message = timer.querySelector('[data-timer-message]');
const response = timer.querySelector('[data-response]');
const elapsed = timer.querySelector('[data-elapsed]');
const stop = timer.querySelector('[data-stop]');
const signIn = timer.querySelector('[data-sign-in]');
const notifications = timer.querySelector('[data-notifications]');
const startButtons = [...document.querySelectorAll('[data-start-task]')];
const submitTask = document.querySelector('[data-submit-task]');
const taskHint = document.querySelector('[data-task-hint]');
const initialHint = taskHint?.textContent;
let canSubmit = submitTask && !submitTask.disabled;
const answerButtons = [...dialog.querySelectorAll('[data-answer]')];
const normalTitle = document.title;
let state;
let syncedAt = 0;
let busy = false;
let signedOut = false;
let syncPending = false;
let snoozeUntil = 0;
let displayedQuestion = '';
let checkedBoundary = '';
let notifiedQuestion = '';

function serverNow() {
    return (state?.server_time ?? 0) + (performance.now() - syncedAt) / 1000;
}

function duration(seconds) {
    const value = Math.max(0, Math.floor(seconds));
    const minutes = String(Math.floor(value / 60) % 60).padStart(2, '0');
    return Math.floor(value / 3600) + ':' + minutes + ':' + String(value % 60).padStart(2, '0');
}

function formatStop(last) {
    if (last?.stop_reason !== 'missed') return '';
    return 'Таймер остановлен из-за пропуска проверки. Пропущенное время можно добавить в табеле.';
}

function render() {
    const run = state?.run;
    const now = serverNow();
    const key = run ? run.id + '/' + run.question : '';
    const asking = run && now >= run.question_at && now < run.deadline_at && !signedOut;
    timer.toggleAttribute('data-running', Boolean(run));
    heading.textContent = run?.title ?? 'Таймер не запущен';
    elapsed.textContent = duration(run ? now - run.started_at : 0);
    stop.hidden = !run || signedOut;
    [stop, ...answerButtons].forEach(button => { button.disabled = busy || signedOut; });
    startButtons.forEach(button => { button.disabled = busy || signedOut || !!run; });
    if (submitTask) {
        const runningHere = run?.task_id === Number(submitTask.dataset.submitTask);
        if (runningHere) {
            canSubmit = true;
            const badge = document.querySelector('.badge[data-status="assigned"]');
            if (badge) {
                badge.dataset.status = 'working';
                badge.textContent = 'В работе';
            }
        }
        submitTask.disabled = busy || signedOut || runningHere || !canSubmit;
        taskHint.textContent = runningHere ? 'Для отправки на приёмку остановите таймер этой задачи.'
            : [run ? 'Перед запуском остановите таймер другой задачи.' : '', canSubmit ? '' : initialHint].filter(Boolean).join(' ');
    }

    if (run && now >= run.question_at && !signedOut && !busy) {
        const boundary = key + (now >= run.deadline_at ? '/end' : '/start');
        if (checkedBoundary !== boundary) {
            checkedBoundary = boundary;
            void synchronize();
        }
    }
    if (asking && now >= snoozeUntil) {
        if (!dialog.open) dialog.showModal();
        if (displayedQuestion !== key) {
            displayedQuestion = key;
            response.textContent = '';
        }
        dialog.querySelector('[data-deadline]').textContent = 'Осталось ' + duration(Math.ceil(run.deadline_at - now));
        document.title = Math.floor(now) % 2 === 0 ? 'Подтвердите активность' : normalTitle;
        if (key !== notifiedQuestion && 'Notification' in window && Notification.permission === 'granted') {
            notifiedQuestion = key;
            try { new Notification('Вы продолжаете работу?', {body: run.title, tag: 'worktime-activity'}); }
            catch { /* The dialog remains available on browsers that restrict this constructor. */ }
        }
    } else {
        if (dialog.open) dialog.close();
        document.title = normalTitle;
    }
}

async function synchronize(command) {
    if (busy) {
        if (!command) syncPending = true;
        return false;
    }
    busy = true;
    if (command) {
        message.textContent = 'Отправка…';
        response.textContent = 'Отправка…';
    }
    render();
    try {
        const options = {cache: 'no-store', signal: AbortSignal.timeout(8000)};
        if (command) {
            options.method = 'POST';
            options.headers = {'Content-Type': 'application/json', 'X-CSRF-Token': timer.dataset.csrf};
            options.body = JSON.stringify(command);
        }
        const result = await fetch('/timer', options);
        const data = await result.json();
        if (result.status === 401) {
            signedOut = true;
            signIn.hidden = false;
            message.textContent = data.error ?? 'Войдите снова.';
            return false;
        }
        signedOut = false;
        signIn.hidden = true;
        if (typeof data.server_time === 'number') {
            state = data;
            syncedAt = performance.now();
        }
        message.textContent = data.error ?? (state?.run ? '' : formatStop(state?.last_stop));
        response.textContent = data.error ?? '';
        return result.ok || (result.status === 409 && typeof data.server_time === 'number');
    } catch {
        message.textContent = 'Связь с сервером потеряна. Повторите запрос после восстановления связи.';
        response.textContent = message.textContent;
        return false;
    } finally {
        busy = false;
        render();
        if (syncPending) {
            syncPending = false;
            void synchronize();
        }
    }
}

startButtons.forEach(button => {
    const taskId = Number(button.dataset.startTask);
    const key = 'worktime.start.' + timer.dataset.csrf + '.' + taskId;
    let pending;
    button.addEventListener('click', async () => {
        if (busy) return;
        try { pending ??= sessionStorage.getItem(key); } catch { /* Keep the request in memory. */ }
        pending ||= crypto.randomUUID();
        try { sessionStorage.setItem(key, pending); } catch { /* Keep the request in memory. */ }
        if (await synchronize({action: 'start', task_id: taskId, start_request_id: pending})) {
            pending = null;
            try { sessionStorage.removeItem(key); } catch { /* Storage is optional. */ }
        }
    });
});

stop.addEventListener('click', () => {
    if (state?.run) void synchronize({action: 'stop', run_id: state.run.id});
});
answerButtons.forEach(button => button.addEventListener('click', () => {
    if (state?.run) void synchronize({action: button.dataset.answer, run_id: state.run.id, question: state.run.question});
}));
dialog.addEventListener('cancel', () => { snoozeUntil = serverNow() + 3; });
if ('Notification' in window) {
    notifications.hidden = Notification.permission !== 'default';
    notifications.addEventListener('click', async () => {
        const permission = await Notification.requestPermission();
        notifications.hidden = permission !== 'default';
    });
}
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) void synchronize();
});
window.addEventListener('online', () => void synchronize());
window.addEventListener('pageshow', ({persisted}) => {
    if (persisted) void synchronize();
});
setInterval(render, 250);
setInterval(() => { if (!document.hidden && !signedOut) void synchronize(); }, 15000);
void synchronize();
