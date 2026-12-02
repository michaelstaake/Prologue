import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { createContext, runInContext } from 'node:vm';

const script = new URL('../public_html/assets/js/composer-drafts.js', import.meta.url);

function composerFixture(remote = new Map()) {
    const requests = [];
    const listeners = {};
    const input = new EventTarget();
    Object.assign(input, { value: '', disabled: false, readOnly: false });
    const context = createContext({
        appPath: path => '/community' + path,
        getCsrfToken: () => 'fixture-token',
        document: { getElementById: () => null, addEventListener() {}, visibilityState: 'visible' },
        window: { addEventListener: (name, handler) => { listeners[name] = handler; } },
        fetch: (url, options) => new Promise(resolve => requests.push({ url, options, resolve })),
        FormData, AbortSignal, setTimeout, clearTimeout,
    });
    if (existsSync(script)) runInContext(readFileSync(script, 'utf8'), context);
    const chat = { id: 42 };
    const bind = () => context.bindComposerDraft?.(input, chat, 1);
    const settle = async () => {
        const request = requests.shift();
        assert.ok(request, 'expected a draft request');
        assert.equal(request.options.headers['X-Causette-Draft-Account'], '1');
        const current = remote.get(request.url) || { text: '', revision: 0 };
        let status = 200;
        let result = current;
        if (request.options.method === 'POST') {
            assert.equal(request.options.body.get('csrf_token'), 'fixture-token');
            if (Number(request.options.body.get('revision')) !== current.revision) {
                status = 409;
            } else {
                result = { text: request.options.body.get('text'), revision: current.revision + 1 };
                remote.set(request.url, result);
            }
        }
        request.resolve({ ok: status === 200, status, json: async () => result });
        await setImmediate();
        return request;
    };
    const edit = text => {
        input.value = text;
        input.dispatchEvent(new Event('input'));
    };
    return { input, context, requests, bind, settle, edit, listeners, chat };
}

const draftUrl = '/community/api/chat/42/draft';

test('leaving a conversation flushes a draft that another session can reopen', async () => {
    const remote = new Map();
    const desktop = composerFixture(remote);
    desktop.bind();
    assert.equal(desktop.requests[0]?.url, draftUrl);
    await desktop.settle();
    desktop.edit('Review 👋 tomorrow');
    desktop.context.unbindComposerDraft();
    await desktop.settle();
    const mobile = composerFixture(remote);
    mobile.bind();
    await mobile.settle();
    assert.equal(mobile.input.value, 'Review 👋 tomorrow');
});

test('a late restore and conflicting write both preserve the local text and the other device version', async () => {
    const remote = new Map([[draftUrl, { text: 'From phone', revision: 4 }]]);
    const desktop = composerFixture(remote);
    desktop.bind();
    desktop.edit('From keyboard');
    await desktop.settle();
    assert.equal(desktop.input.value, 'From keyboard');
    assert.equal(desktop.requests.length, 0);
    assert.equal(remote.get(draftUrl).text, 'From phone');

    const fresh = composerFixture(remote);
    fresh.bind();
    await fresh.settle();
    fresh.edit('Saved locally');
    remote.set(draftUrl, { text: 'Newer phone edit', revision: 5 });
    fresh.context.unbindComposerDraft();
    await fresh.settle();
    assert.equal(fresh.requests.length, 0);
    assert.equal(remote.get(draftUrl).text, 'Newer phone edit');
});

test('a confirmed send clears only the current draft and never a newer edit on another device', async () => {
    const remote = new Map([[draftUrl, { text: 'Message to send', revision: 3 }]]);
    const desktop = composerFixture(remote);
    desktop.bind();
    await desktop.settle();
    desktop.context.clearSentComposerDraft(desktop.input, 'Message to send');
    await desktop.settle();
    assert.equal(desktop.input.value, '');
    assert.deepEqual(remote.get(draftUrl), { text: '', revision: 4 });

    desktop.edit('Second message');
    remote.set(draftUrl, { text: 'Keep this phone edit', revision: 5 });
    desktop.context.clearSentComposerDraft(desktop.input, 'Second message');
    await desktop.settle();
    assert.equal(remote.get(draftUrl).text, 'Keep this phone edit');
    assert.equal(desktop.input.value, 'Keep this phone edit');
});

test('reopening while a send is pending shares state with the original composer', async () => {
    const remote = new Map([[draftUrl, { text: 'Message to send', revision: 3 }]]);
    const desktop = composerFixture(remote);
    desktop.bind();
    await desktop.settle();
    const finishSend = desktop.context.beginComposerDraftSend?.(desktop.input, desktop.input.value);
    assert.equal(typeof finishSend, 'function');
    desktop.context.unbindComposerDraft();
    const reopened = new EventTarget();
    reopened.value = '';
    desktop.context.bindComposerDraft(reopened, desktop.chat, 1);
    await desktop.settle();
    assert.equal(reopened.value, 'Message to send');
    finishSend(true);
    await desktop.settle();
    assert.equal(reopened.value, '');
    assert.equal(remote.get(draftUrl).text, '');
});

test('debouncing an edit during an older request still saves the newer edit', async () => {
    const remote = new Map();
    const desktop = composerFixture(remote);
    let debounce;
    desktop.context.setTimeout = callback => { debounce = callback; return 1; };
    desktop.bind();
    await desktop.settle();
    desktop.edit('First');
    debounce();
    desktop.edit('Second');
    debounce();
    await desktop.settle();
    await desktop.settle();
    assert.equal(remote.get(draftUrl).text, 'Second');
});

test('a confirmed send can clear a matching draft even while its initial load is pending', async () => {
    const remote = new Map([[draftUrl, { text: 'Already on server', revision: 4 }]]);
    const desktop = composerFixture(remote);
    desktop.bind();
    desktop.edit('Already on server');
    desktop.context.clearSentComposerDraft(desktop.input, 'Already on server');
    await desktop.settle();
    await desktop.settle();
    assert.equal(desktop.input.value, '');
    assert.equal(remote.get(draftUrl).text, '');
});

test('a confirmed send before the initial load advances even an empty draft revision', async () => {
    const remote = new Map();
    const desktop = composerFixture(remote);
    desktop.bind();
    desktop.edit('Quick send');
    desktop.context.clearSentComposerDraft(desktop.input, 'Quick send');
    await desktop.settle();
    await desktop.settle();
    assert.deepEqual(remote.get(draftUrl), { text: '', revision: 1 });
});
