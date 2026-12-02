import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const asset = new URL('../public_html/assets/js/settings-autosave.js', import.meta.url);

function fixture() {
    const calls = [];
    let active;
    let bind;
    function mount(entries = []) {
        if (active) active.form.isConnected = false;
        const listeners = new Map();
        const messages = [];
        const status = { set textContent(value) { messages.push(value); }, setAttribute() {}, classList: { toggle() {} } };
        const submit = { hidden: false };
        const form = {
            action: 'https://causette.test/community/admin/accounts',
            dataset: { autosave: '' },
            entries: [['csrf_token', 'token'], ['invite_code_required', '1'], ...entries],
            isConnected: true,
            checkValidity: () => true,
            querySelector: selector => selector === '[type="submit"]' ? submit : null,
            hasAttribute: () => false,
            closest: () => null,
            append() {},
            addEventListener(name, callback) { listeners.set(name, callback); },
            dispatchEvent() {},
        };
        active = { calls, form, status, messages, submit, listeners, mount };
        bind?.();
        return active;
    }
    const document = { querySelectorAll: () => [active.form], createElement: () => active.status, addEventListener() {} };
    const window = {
        location: new URL('https://causette.test/community/settings'),
        registerRouteLifecycleHook(type, hook) { if (type === 'after') bind = hook; },
        CAUSETTE_UI: { labels: {
            notification_settings_saving: 'Saving', notification_settings_saved: 'Saved',
            notification_settings_save_failed: 'Failed', failed_to_save_settings: 'Invalid',
        } },
    };
    const fetch = (url, options) => new Promise(resolve => calls.push({ url, options, resolve }));
    const FormData = function (element) { return element.entries.slice(); };
    const initial = mount();
    assert.ok(existsSync(asset), 'the settings page needs an autosave handler');
    runInNewContext(readFileSync(asset, 'utf8'), { document, window, fetch, FormData, URL, URLSearchParams });
    return initial;
}

const tick = () => new Promise(resolve => setImmediate(resolve));
const response = (ok, data) => ({ ok, headers: new Headers({ 'Content-Type': 'application/json' }), json: async () => data });

test('settings save modified values and confirm when the server accepts them', async () => {
    const { calls, form, messages, submit, listeners } = fixture();
    assert.equal(submit.hidden, true);
    form.entries.push(['invites_enabled', '1']);
    listeners.get('change')({ target: { name: 'invites_enabled' } });
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, form.action);
    assert.equal(calls[0].options.body.get('csrf_token'), 'token');
    assert.equal(calls[0].options.body.get('invites_enabled'), '1');
    assert.equal(calls[0].options.redirect, 'error');
    assert.deepEqual(messages.slice(-1), ['Saving']);
    calls[0].resolve(response(true, { success: true }));
    await tick();
    assert.deepEqual(messages.slice(-1), ['Saved']);
});

test('rapid settings changes are sent in sequence, and a rejection remains retryable', async () => {
    const { calls, form, messages, submit, listeners } = fixture();
    form.entries.push(['invite_codes_per_user', '4']);
    listeners.get('change')({ target: { name: 'invite_codes_per_user' } });
    form.entries[2][1] = '5';
    listeners.get('change')({ target: { name: 'invite_codes_per_user' } });
    assert.equal(calls.length, 1);
    assert.equal(calls[0].options.body.get('invite_codes_per_user'), '4');
    calls[0].resolve(response(true, { success: true }));
    await tick();
    assert.equal(calls.length, 2);
    assert.equal(calls[1].options.body.get('invite_codes_per_user'), '5');
    calls[1].resolve(response(false, { success: false }));
    await tick();
    assert.equal(messages.at(-1), 'Failed');
    assert.equal(submit.hidden, false);
    listeners.get('submit')({ preventDefault() {} });
    calls[2].resolve(response(true, { success: true }));
    await tick();
    assert.equal(messages.at(-1), 'Saved');
    assert.equal(submit.hidden, true);
});

test('settings reopen before the previous save completes without sending stale settings or sending out of order', async () => {
    const { calls, form, listeners, mount } = fixture();
    form.entries.push(['invite_codes_per_user', '4']);
    listeners.get('change')({ target: { name: 'invite_codes_per_user' } });
    form.entries[2][1] = '5';
    listeners.get('change')({ target: { name: 'invite_codes_per_user' } });

    const reopened = mount([['invite_codes_per_user', '3']]);
    reopened.form.entries.push(['invites_enabled', '1']);
    reopened.listeners.get('change')({ target: { name: 'invites_enabled' } });
    assert.equal(calls.length, 1, 'a replacement form must wait for the earlier write');
    calls[0].resolve(response(true, { success: true }));
    await tick();
    assert.equal(calls.length, 2);
    assert.equal(calls[1].options.body.get('invite_codes_per_user'), '5', 'the pending edit survives the stale replacement form');
    assert.equal(calls[1].options.body.get('invites_enabled'), '1', 'the latest edit survives the older queued write');
    assert.deepEqual(calls[1].options.body.getAll('settings_changed[]'), ['invite_codes_per_user', 'invites_enabled']);
    calls[1].resolve(response(true, { success: true }));
    await tick();
    assert.equal(reopened.messages.at(-1), 'Saved');
});

test('the Documents settings dialog uses the same labelled close control as other dialogs', () => {
    const view = readFileSync(new URL('../public_html/app/views/settings.php', import.meta.url), 'utf8');
    assert.ok(/<button[^>]+data-modal-close="cp-documents-modal"[^\n]+ui\.close[^\n]*>&times;<\/button>/.test(view));
});
