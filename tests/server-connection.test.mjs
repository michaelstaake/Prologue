import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { createContext, runInContext } from 'node:vm';

const app = readFileSync(new URL('../public_html/assets/js/app.js', import.meta.url), 'utf8');
const origin = 'https://fixture.example.test';
const probePath = '/community/api/notifications/recent';

function connectionFixture() {
    const requests = [];
    const events = new Map();
    const timers = new Map();
    const intervals = new Map();
    let time = 0;
    let nextTimer = 0;
    let sidebarRefreshes = 0;
    const panel = () => ({
        hidden: true,
        attributes: { 'aria-hidden': 'true' },
        classList: {
            add(name) { if (name === 'hidden') this.owner.hidden = true; },
            remove(name) { if (name === 'hidden') this.owner.hidden = false; },
            toggle(name, on) { if (name === 'hidden') this.owner.hidden = on; },
        },
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(name, callback) { this[name] = callback; },
    });
    const elements = {
        'server-connection-loading': panel(),
        'server-connection-overlay': panel(),
        'server-connection-retry': panel(),
        'version-update-overlay': panel(),
    };
    for (const element of Object.values(elements)) element.classList.owner = element;

    const context = createContext({
        navigator: { onLine: true },
        document: { getElementById: (id) => elements[id] ?? null, addEventListener() {} },
        window: {
            CAUSETTE_BASE_PATH: '/community', CURRENT_USER_ID: 1, APP_VERSION: '2.0.0-test',
            location: { origin, href: origin + '/community/' },
            addEventListener(name, callback) { events.set(name, callback); },
            fetch: (url, options) => new Promise((resolve, reject) => {
                const signal = options?.signal;
                const entry = {
                    url, signal,
                    respond(status = 200, appVersion = null) {
                        resolve({ status, ok: status < 300, headers: { get: (name) => name === 'X-App-Version' ? appVersion : null } });
                    },
                    fail(error = new TypeError('Failed to fetch')) { reject(error); },
                };
                requests.push(entry);
                signal?.addEventListener('abort', () => reject(signal.reason), { once: true });
            }),
        },
        URL, AbortController,
        setTimeout(callback, delay) {
            const id = ++nextTimer;
            timers.set(id, { callback, at: time + delay });
            return id;
        },
        clearTimeout: (id) => timers.delete(id),
        setInterval(callback) {
            const id = ++nextTimer;
            intervals.set(id, callback);
            return id;
        },
        clearInterval: (id) => intervals.delete(id),
        loadSidebarChats: async () => { sidebarRefreshes += 1; },
    });
    runInContext(app.slice(0, app.indexOf('window.sendFriendRequest =')), context);
    context.fetch = (...args) => context.window.fetch(...args);
    context.bindServerConnectionEvents();
    context.bindServerConnectionOverlayControls();
    context.startShellPolling();

    async function advance(milliseconds) {
        const end = time + milliseconds;
        while (true) {
            const [next] = [...timers].filter(([, timer]) => timer.at <= end).sort((a, b) => a[1].at - b[1].at);
            if (!next) break;
            const [id, timer] = next;
            time = timer.at;
            timers.delete(id);
            timer.callback();
            await setImmediate();
        }
        time = end;
    }

    function fetch(path = '/community/api/chats') {
        const pending = context.window.fetch(path);
        return { ...requests.at(-1), pending };
    }

    async function fail(path, error) {
        const request = fetch(path);
        request.fail(error);
        await assert.rejects(request.pending);
    }

    return {
        advance, fetch, fail, requests, timers, intervals, context,
        loading: elements['server-connection-loading'], alert: elements['server-connection-overlay'],
        versionUpdate: elements['version-update-overlay'],
        probes: () => requests.filter(({ url }) => url === probePath),
        event: (name) => { context.navigator.onLine = name === 'online'; events.get(name)(); },
        manualRetry: () => elements['server-connection-retry'].click(),
        sidebarRefreshes: () => sidebarRefreshes,
    };
}

test('multipart uploads report measured progress and server processing on the mounted endpoint', async () => {
    const { context, versionUpdate } = connectionFixture();
    let request;
    context.XMLHttpRequest = class extends EventTarget {
        upload = new EventTarget();
        open(method, url) { Object.assign(this, { method, url }); }
        send(body) { this.body = body; request = this; }
        getResponseHeader(name) { return name === 'X-App-Version' ? '2.0.0-updated' : null; }
        abort() { this.dispatchEvent(new Event('abort')); this.dispatchEvent(new Event('loadend')); }
    };
    const phases = [];
    const data = new FormData();
    data.append('csrf_token', 'fixture');
    const pending = context.uploadMultipart('/api/attachments/upload', data, (...event) => phases.push(event));
    assert.equal(request.method, 'POST');
    assert.equal(request.url, '/community/api/attachments/upload');
    assert.equal(request.body, data);
    request.upload.dispatchEvent(Object.assign(new Event('progress'), { lengthComputable: false }));
    request.upload.dispatchEvent(Object.assign(new Event('progress'), { lengthComputable: true, loaded: 4, total: 10 }));
    request.upload.dispatchEvent(new Event('load'));
    assert.deepEqual(phases, [[null], [0.4], [1, true]]);
    request.status = 200;
    request.responseText = '{"success":true}';
    request.dispatchEvent(new Event('load'));
    request.dispatchEvent(new Event('loadend'));
    const result = await pending;
    assert.equal(result.status, 200);
    assert.equal(result.text, request.responseText);
    assert.equal(versionUpdate.hidden, false);

    const cancellation = new AbortController();
    const cancelled = context.uploadMultipart('/api/attachments/upload', data, undefined, cancellation.signal);
    cancellation.abort();
    await assert.rejects(cancelled, { name: 'AbortError' });
});

test('a one-second interruption only shows loading and resumes polling on recovery', async () => {
    const fixture = connectionFixture();
    await fixture.fail();
    assert.equal(fixture.loading.hidden, false);
    assert.equal(fixture.loading.attributes['aria-hidden'], 'false');
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.intervals.size, 0);

    await fixture.advance(1000);
    assert.equal(fixture.probes().length, 1);
    fixture.probes()[0].respond();
    await setImmediate();
    assert.equal(fixture.loading.hidden, true);
    assert.equal(fixture.loading.attributes['aria-hidden'], 'true');
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.sidebarRefreshes(), 1);
    assert.equal(fixture.intervals.size, 1);

    await fixture.advance(20_000);
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.probes().length, 1);
    assert.equal(fixture.timers.size, 0);
});

test('a continuing outage shows one alert at ten seconds and bounds a stuck probe', async () => {
    const fixture = connectionFixture();
    await fixture.fail();
    await fixture.advance(1000);
    assert.equal(fixture.probes().length, 1);
    assert.equal(fixture.probes()[0].signal.aborted, false);

    await fixture.advance(4000);
    assert.equal(fixture.probes()[0].signal.aborted, true);
    await fixture.fail();
    await fixture.advance(4999);
    assert.equal(fixture.loading.hidden, false);
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.probes().filter(({ signal }) => !signal.aborted).length, 1);

    await fixture.advance(1);
    assert.equal(fixture.loading.hidden, true);
    assert.equal(fixture.alert.hidden, false);
    assert.equal(fixture.alert.attributes['aria-hidden'], 'false');
    fixture.manualRetry();
    assert.equal(fixture.probes().filter(({ signal }) => !signal.aborted).length, 1);

    fixture.probes().at(-1).respond();
    await setImmediate();
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.alert.attributes['aria-hidden'], 'true');
    await fixture.fail();
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.loading.hidden, false, 'A later outage starts a new grace period');
});

test('only current same-origin requests affect health while normal HTTP responses still work', async () => {
    const fixture = connectionFixture();
    const external = 'https://provider.example.test/status';
    await fixture.fail(external);
    await fixture.fail('/community-other/api/chats');
    await fixture.fail('/community/assets/locales/emoji-fr.json');
    await fixture.fail(undefined, new DOMException('Aborted', 'AbortError'));
    assert.equal(fixture.loading.hidden, true);

    const older = fixture.fetch();
    await fixture.fail();
    older.respond();
    await older.pending;
    const outside = fixture.fetch(external);
    outside.respond();
    await outside.pending;
    const cachedAsset = fixture.fetch('/community/assets/locales/emoji-fr.json');
    cachedAsset.respond();
    await cachedAsset.pending;
    const gateway = fixture.fetch();
    gateway.respond(503);
    assert.equal((await gateway.pending).status, 503);
    assert.equal(fixture.loading.hidden, false);

    const late = fixture.fetch();
    const healthy = fixture.fetch();
    healthy.respond(401);
    assert.equal((await healthy.pending).status, 401);
    assert.equal(fixture.loading.hidden, true);
    late.fail();
    await assert.rejects(late.pending);
    assert.equal(fixture.loading.hidden, true);
});

test('a maintenance response announces the new application version without a connection warning', async () => {
    const fixture = connectionFixture();
    const maintenance = fixture.fetch();
    maintenance.respond(503, '2.0.0-updated');
    assert.equal((await maintenance.pending).status, 503);
    assert.equal(fixture.versionUpdate.hidden, false);
    assert.equal(fixture.loading.hidden, true);
    assert.equal(fixture.alert.hidden, true);
});

test('offline starts the grace period and online triggers an immediate connectivity check', async () => {
    const fixture = connectionFixture();
    fixture.event('offline');
    assert.equal(fixture.loading.hidden, false);
    assert.equal(fixture.alert.hidden, true);
    await fixture.advance(500);
    fixture.event('online');
    assert.equal(fixture.probes().length, 1);
    fixture.probes()[0].respond();
    await setImmediate();
    await fixture.advance(10_000);
    assert.equal(fixture.loading.hidden, true);
    assert.equal(fixture.alert.hidden, true);
    assert.equal(fixture.probes().length, 1);
});
