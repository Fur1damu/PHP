import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp, readFile, realpath, rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {basename, dirname, join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const [origin, credentialsFile] = process.argv.slice(2);
const executable = process.env.CHROME_BINARY;
assert(executable && origin && credentialsFile, 'Usage: CHROME_BINARY=... node tests/browser.mjs http://127.0.0.1:8080 seed.txt');
const base = new URL(origin);
assert.equal(base.hostname, '127.0.0.1', 'Run against a loopback test instance.');
const credentials = new Map((await readFile(credentialsFile, 'utf8')).trim().split(/\r?\n/).map(line => line.trim().split(/\s+/, 2)));
const profile = await mkdtemp(join(tmpdir(), 'worktime-chrome-'));
const chrome = spawn(executable, [
    '--headless', '--no-first-run', '--disable-background-networking', '--remote-debugging-port=0',
    '--user-data-dir=' + profile, 'about:blank',
], {stdio: 'ignore', windowsHide: true});
const stopped = new Promise(resolve => {
    chrome.once('close', resolve);
    chrome.once('error', resolve);
});

async function waitFor(probe, label, timeout = 9000) {
    const deadline = Date.now() + timeout;
    do {
        const result = await probe();
        if (result) return result;
        await delay(120);
    } while (Date.now() < deadline);
    assert.fail('Timed out: ' + label);
}

let socket;
try {
    const devTools = await waitFor(
        () => readFile(join(profile, 'DevToolsActivePort'), 'utf8').catch(() => null),
        'Chrome DevTools',
    );
    const [port] = devTools.split(/\r?\n/);
    const [target] = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
    socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
        socket.addEventListener('open', resolve, {once: true});
        socket.addEventListener('error', reject, {once: true});
    });

    const pending = new Map();
    const errors = [];
    let id = 0;
    socket.addEventListener('message', ({data}) => {
        const message = JSON.parse(data);
        if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.text);
        const request = pending.get(message.id);
        if (!request) return;
        pending.delete(message.id);
        if (message.error) request.reject(new Error(message.error.message));
        else request.resolve(message.result);
    });

    function send(method, params = {}) {
        return new Promise((resolve, reject) => {
            pending.set(++id, {resolve, reject});
            socket.send(JSON.stringify({id, method, params}));
        });
    }

    async function evaluate(expression) {
        const result = await send('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true});
        if (result.exceptionDetails) {
            throw new Error(result.exceptionDetails.exception?.description ?? result.exceptionDetails.text);
        }
        return result.result.value;
    }

    function page(expression, timeout) {
        return waitFor(async () => {
            try {
                return await evaluate(expression);
            } catch (error) {
                if (!/navigat|context/i.test(error.message)) throw error;
                return false;
            }
        }, expression, timeout);
    }

    const element = selector => 'document.querySelector(' + JSON.stringify(selector) + ')';
    const dialog = element('[data-activity]') + '?.open';
    const click = selector => evaluate(element(selector) + '.click(); true');

    async function navigate(path, selector) {
        await send('Page.navigate', {url: new URL(path, base).href});
        await page('location.pathname === ' + JSON.stringify(path.split('?')[0]) + ' && !!' + element(selector));
    }

    async function submit(selector, values = {}) {
        await evaluate('(() => {const form=' + element(selector) + '; for (const [name,value] of Object.entries('
            + JSON.stringify(values) + ')) form.elements.namedItem(name).value=value; form.requestSubmit(); return true;})()');
    }

    async function login(email, selector) {
        const original = credentials.get(email);
        assert(original, 'Seed output is missing a test user.');
        const password = 'demo-' + original + '!';
        const form = 'form[action="/login"]';
        await navigate('/login', form);
        await submit(form, {email, password});
        await page('location.pathname === "/tasks" || !!document.querySelector("[role=alert]")');
        if (await evaluate('location.pathname === "/login"')) {
            await submit(form, {email, password: original});
            await page('location.pathname === "/profile" && !!document.querySelector("[name=current]")');
            await submit('form[action="/profile"]', {current: original, password});
            await page('location.pathname === "/profile" && document.body?.textContent.includes("Изменения сохранены")');
            await navigate('/tasks', selector);
        }
        await page('location.pathname === "/tasks" && !!' + element(selector));
    }

    function offline(value) {
        return send('Network.emulateNetworkConditions', {
            offline: value, latency: 0, downloadThroughput: value ? 0 : -1, uploadThroughput: value ? 0 : -1,
        });
    }

    await send('Runtime.enable');
    await send('Page.enable');
    await send('Network.enable');
    const createForm = 'form[action="/tasks"]';
    await login('manager1@example.test', createForm);
    const createButton = 'details > summary.button';
    assert.equal(await evaluate(element(createButton) + '.textContent.trim()'), 'Создать задачу');
    await click(createButton);
    await page(element(createForm) + '.parentElement.open');
    await submit(createForm, {title: 'Браузерная проверка'});
    const task = await page('location.pathname === "/task" && document.title.includes("Браузерная проверка") && location.search');

    const editAction = 'input[name="action"][value="edit"]';
    const editForm = 'form[action="/task"]:has(' + editAction + ')';
    const editButton = 'details:has(> form[action="/task"] ' + editAction + ') > summary';
    assert.equal(await evaluate(element(editButton) + '.textContent.trim()'), 'Редактировать задачу');
    await click(editButton);
    await page(element(editForm) + '.parentElement.open');
    await submit(editForm, {title: 'Уточнённая задача', description: 'Новое описание'});
    await page('location.pathname === "/task" && document.title.includes("Уточнённая задача")');
    assert.match(await evaluate('document.body.textContent'), /Новое описание/);

    await submit('form[action="/logout"]');
    await page('location.pathname === "/login"');
    await login('employee1@example.test', '[data-timer]');
    await navigate('/task' + task, '[data-start-task]');
    assert.match(await evaluate('document.title'), /Уточнённая задача/);
    assert.equal(await evaluate('!!' + element(editForm)), false);
    await page('!' + element('[data-start-task]') + '.disabled');
    assert.equal(await evaluate(element('[data-submit-task]') + '.disabled'), true);
    await click('[data-start-task]');
    await page(dialog);
    assert.equal(await evaluate(element('[data-submit-task]') + '.disabled'), true);
    assert.equal(await evaluate(element('[data-start-task]') + '.disabled'), true);
    assert.equal(await evaluate(element('.badge') + '.dataset.status'), 'working');

    await send('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27});
    await send('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27});
    await page('!' + dialog, 2000);
    await page(dialog, 5000);

    const answer = '[data-answer="continue"]';
    await offline(true);
    await click(answer);
    await page(element('[data-response]') + '.textContent.includes("Связь с сервером потеряна")');
    await offline(false);
    await evaluate('window.dispatchEvent(new Event("online")); true');
    await page(dialog + ' && !' + element(answer) + '.disabled');
    await click(answer);
    await page('fetch("/timer").then(r=>r.json()).then(s=>s.run?.question===2)');
    await page(dialog, 6500);
    await page(element('[data-timer-message]') + '.textContent.includes("пропуска проверки")', 20000);
    await page('!' + element('[data-submit-task]') + '.disabled');
    await click('[data-submit-task]');
    await page('!!' + element('[data-status="review"]'));
    assert.equal(await evaluate('!!' + element('[data-start-task]')), false);

    await send('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true});
    await page('window.innerWidth === 390');
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true, 'Page overflows on narrow viewport');
    await send('Network.clearBrowserCookies');
    await evaluate('window.dispatchEvent(new Event("online")); true');
    await page('!' + element('[data-sign-in]') + '.hidden');
    assert.deepEqual(errors, []);
    console.log('Browser checks passed: task creation and editing, timer, Esc, offline retry, auto-stop, narrow layout, and session loss.');
} finally {
    socket?.close();
    chrome.kill();
    await stopped;
    const resolved = await realpath(profile);
    if (dirname(resolved) === await realpath(tmpdir()) && basename(resolved).startsWith('worktime-chrome-')) {
        await rm(resolved, {recursive: true, force: true, maxRetries: 5, retryDelay: 250});
    }
}
