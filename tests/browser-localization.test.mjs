import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';

const notifications = readFileSync(new URL('../public_html/assets/js/notification.js', import.meta.url), 'utf8');
const users = readFileSync(new URL('../public_html/assets/js/user.js', import.meta.url), 'utf8');
const threads = readFileSync(new URL('../public_html/assets/js/threads.js', import.meta.url), 'utf8');

test('permission badges use the account language without changing their state', () => {
    const labels = {
        permission_allowed: 'Autorisé',
        permission_ask_first: 'Demander d’abord',
        permission_blocked: 'Bloqué',
        permission_unknown: 'Inconnu',
    };
    const context = createContext({ window: {}, uiText: (key) => labels[key] });
    runInContext(notifications, context);

    const cases = [
        ['granted', 'granted', labels.permission_allowed],
        ['prompt', 'prompt', labels.permission_ask_first],
        ['denied', 'denied', labels.permission_blocked],
        [null, 'info', labels.permission_unknown],
    ];
    for (const [state, kind, label] of cases) {
        const badge = context.mapPermissionStateToBadge(state);
        assert.equal(badge.kind, kind);
        assert.equal(badge.label, label);
    }
});

test('a permissions test recovers the localized button label when the prior label is empty', async () => {
    let onClick;
    const button = {
        disabled: false,
        textContent: '',
        dataset: { browserPermissionTest: 'camera' },
        addEventListener(name, handler) { if (name === 'click') onClick = handler; },
    };
    const context = createContext({
        document: {
            getElementById: () => ({}),
            querySelectorAll: () => [button],
        },
        window: {},
        uiText: (key) => ({ testing: 'Test en cours…', test_permission: 'Tester' })[key],
    });
    runInContext(notifications, context);
    context.testBrowserPermission = async () => {};
    context.updateBrowserPermissionsStatuses = async () => {};
    context.bindBrowserPermissionChecks();
    await onClick();
    assert.equal(button.disabled, false);
    assert.equal(button.textContent, 'Tester');
});

test('native username search validation agrees with the localized feedback', async () => {
    const validation = [];
    const feedback = [];
    const label = 'Utilisez uniquement des lettres, des chiffres et des tirets.';
    const input = {
        value: 'nom invalide',
        setCustomValidity: (message) => validation.push(message),
        reportValidity() {},
    };
    const context = createContext({
        document: {
            getElementById: (id) => ({
                'user-search-input': input,
                'user-search-results': {},
            })[id],
        },
        uiText: (key) => key === 'use_only_letters_numbers_and_dashes' ? label : key,
        showToast: (message) => feedback.push(message),
    });
    runInContext(users, context);

    await context.searchUsers({ preventDefault() {} });

    assert.deepEqual(validation, [label]);
    assert.deepEqual(feedback, [label]);
});

test('post and message searches use localized progress and empty results', async () => {
    const results = { innerHTML: '', isConnected: true };
    const labels = {
        search_pending: 'Recherche en cours…',
        search_no_posts: 'Aucune publication trouvée.',
        search_no_messages: 'Aucun message trouvé.',
    };
    const context = createContext({
        document: { getElementById: () => results },
        AbortController, URLSearchParams,
        fetch: async () => ({ ok: true, json: async () => ({}) }),
        appPath: (path) => path,
        uiText: (key) => labels[key],
        escapeHtml: (label) => label,
    });
    runInContext(users, context);

    for (const [method, label] of [
        [context.searchPostsPage, labels.search_no_posts],
        [context.searchMessagesPage, labels.search_no_messages],
    ]) {
        const pending = method('test', 1);
        assert.match(results.innerHTML, new RegExp(labels.search_pending));
        await pending;
        assert.match(results.innerHTML, new RegExp(label));
    }
});

test('the newest search keeps its results when an older response arrives late', async () => {
    const results = { innerHTML: '', isConnected: true };
    const requests = [];
    const context = createContext({
        document: { getElementById: () => results },
        AbortController, URLSearchParams,
        fetch: (url, {signal}) => new Promise(resolve => requests.push({url, signal, resolve})),
        appPath: path => path,
        uiText: key => key,
        escapeHtml: text => text,
    });
    runInContext(users, context);
    const older = context.searchMessagesPage('release', 1, true);
    const latest = context.searchMessagesPage('', 1, true);
    assert.match(requests[1].url, /[?&]saved=1/);
    assert.ok(requests[0].signal.aborted);
    requests[1].resolve({ok: true, json: async () => ({messages: []})});
    await latest;
    requests[0].resolve({ok: true, json: async () => ({messages: []})});
    await older;
    assert.match(results.innerHTML, /no_saved_messages/);
});

test('message search opens ordinary messages and exact thread replies inside the mounted app', async () => {
    const results = { innerHTML: '', isConnected: true, querySelectorAll: () => [] };
    const commonFields = {
        chat_title: 'Roadmap',
        chat_type_normalized: 'group',
        chat_number_formatted: '0000-0000-0000-0008',
        sender_username: 'alex',
    };
    const messages = [
        { ...commonFields, message_id: 12, content: 'Top-level roadmap message' },
        { ...commonFields, thread_root_id: 5, thread_reply_id: 12, content: 'Roadmap reply' },
    ];
    const context = createContext({
        document: { getElementById: () => results },
        AbortController, URLSearchParams,
        fetch: async () => ({ ok: true, json: async () => ({ messages }) }),
        appPath: path => `/discussion${path}`,
        uiText: key => key,
        escapeHtml: text => text.replaceAll('&', '&amp;'),
        stripMessageMentions: text => text,
        formatCompactMessageTimestamp: text => text,
        showToast: (message) => assert.fail(message),
        window: {},
    });
    runInContext(users, context);
    context.replaceElementMarkup = (target, markup) => { target.innerHTML = markup; };
    await context.searchMessagesPage('Roadmap', 1);
    assert.match(results.innerHTML, /href="\/discussion\/c\/0000-0000-0000-0008\?msg=12"/);
    assert.match(results.innerHTML, /href="\/discussion\/c\/0000-0000-0000-0008\?thread=5&amp;reply=12"/);
    assert.match(results.innerHTML, /search_thread_reply/);
});

test('a thread reply deep link focuses the reply and polling updates text without replacing attachments', async () => {
    const nodes = new Map();
    let scrolledReply;
    function element() {
        return {
            dataset: {},
            children: [],
            attributes: {},
            setAttribute(name, value) { this.attributes[name] = value; },
            getAttribute(name) { return this.attributes[name]; },
            addEventListener() {},
            contains(node) { return this.children.includes(node); },
            append(...children) {
                for (const child of children) {
                    if (typeof child === 'object') child.parent = this;
                    this.children.push(child);
                }
            },
            replaceChildren(...children) { this.children = children; },
            insertBefore(child) { child.parent = this; this.children.push(child); },
            replaceWith(node) {
                node.parent = this.parent;
                this.parent.children[this.parent.children.indexOf(this)] = node;
            },
            remove() { this.parent.children = this.parent.children.filter(child => child !== this); },
            querySelector(selector) {
                const existing = /^\[data-thread-reply="(\d+)"\]$/.exec(selector)?.[1];
                if (existing) return this.children.find(child => child.dataset.threadReply === existing);
                if (!nodes.has(selector)) nodes.set(selector, element());
                return nodes.get(selector);
            },
            scrollIntoView() { scrolledReply = this.dataset.threadReply; },
            focus() {},
            showModal() { this.open = true; },
        };
    }
    const dialog = element();
    dialog.querySelector('[data-thread-form]').elements = { content: element() };
    const urls = [];
    let poll;
    const attachments = [{ original_name: 'fixture.png', is_deleted: true }];
    let refreshed = [{ id: 12, content: 'Updated reply', edited_at: '2026-12-03', attachments }];
    const context = createContext({
        document: { getElementById: () => dialog, createElement: element, addEventListener() {}, visibilityState: 'visible' },
        location: { search: '?thread=5&reply=12' },
        AbortController, URLSearchParams, queueMicrotask,
        setInterval: callback => { poll = callback; return 1; },
        registerRouteLifecycleHook() {},
        appPath: path => `/discussion${path}`,
        uiText: key => key,
        currentChat: { id: 8 },
        formatCompactMessageTimestamp: text => text,
        decodeStoredMentionsToPlainText: text => text,
        normalizeAttachment: value => value,
        fetch: async url => {
            urls.push(url);
            return { ok: true, json: async () => ({
                chat_id: 8,
                root: { id: 5, content: 'Roadmap' },
                replies: urls.length === 1 ? [{ id: 12, content: 'First reply', attachments }] : [],
                refreshed: urls.length === 1 ? [] : refreshed,
            }) };
        },
    });
    runInContext(threads, context);
    context.bindThreadDialog();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(urls, ['/discussion/api/threads/5?reply=12']);
    assert.equal(scrolledReply, '12');
    const replies = dialog.querySelector('[data-thread-replies]');
    const files = replies.children[0].children[2];
    poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(urls[1], '/discussion/api/threads/5?after=12&refresh=12');
    assert.equal(replies.children[0].children[1].textContent, 'Updated reply');
    assert.equal(replies.children[0].getAttribute('aria-current'), 'true');
    assert.equal(replies.children[0].children[2], files);
    refreshed = [];
    poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(replies.children, []);
});

test('a stale reply deep link retries only its mounted thread and respects cancellation', async () => {
    const rootData = { chat_id: 8, root: { id: 5, content: 'Roadmap' }, replies: [] };
    const endpoint = '/discussion/api/threads/5';
    const wait = () => new Promise(resolve => setImmediate(resolve));
    const response = (status, data) => ({ status, ok: status === 200, json: async () => data });

    function bind(fetchResponse) {
        const nodes = new Map();
        const urls = [];
        let reset;
        const element = () => ({
            dataset: {}, children: [],
            addEventListener() {},
            setAttribute() {},
            append(...items) { this.children.push(...items); },
            replaceChildren(...items) { this.children = items; },
        });
        const dialog = Object.assign(element(), {
            showModal() { this.open = true; },
            close() { this.open = false; },
            querySelector(selector) {
                if (!nodes.has(selector)) nodes.set(selector, element());
                return nodes.get(selector);
            },
        });
        const form = dialog.querySelector('[data-thread-form]');
        form.elements = { content: element() };
        form.querySelector = selector => selector === 'button[type="submit"]' ? element() : null;
        const context = createContext({
            document: { getElementById: () => dialog, createElement: element, addEventListener() {} },
            location: { search: '?thread=5&reply=12' },
            AbortController, URLSearchParams, queueMicrotask,
            setInterval: () => 1,
            clearInterval() {},
            registerRouteLifecycleHook(type, callback) { if (type === 'before') reset = callback; },
            appPath: path => `/discussion${path}`,
            uiText: key => key,
            uiActionError: (_error, key) => key,
            currentChat: { id: 8 },
            formatCompactMessageTimestamp: text => text,
            decodeStoredMentionsToPlainText: text => text,
            fetch: async (url, {signal}) => {
                urls.push(url);
                return fetchResponse(url, signal);
            },
        });
        runInContext(threads, context);
        context.bindThreadDialog();
        return { urls, dialog, reset };
    }

    const found = bind(url => url.endsWith('?reply=12') ? response(404, {}) : response(200, rootData));
    await wait();
    assert.deepEqual(found.urls, [endpoint + '?reply=12', endpoint]);
    assert.equal(found.dialog.dataset.loadedThreadId, '5');

    const refused = bind(() => response(403, {}));
    await wait();
    assert.deepEqual(refused.urls, [endpoint + '?reply=12']);
    assert.equal(refused.dialog.dataset.loadedThreadId, undefined);

    const mismatched = bind(url => url.endsWith('?reply=12') ? response(404, {}) : response(200, {...rootData, chat_id: 9}));
    await wait();
    assert.deepEqual(mismatched.urls, [endpoint + '?reply=12', endpoint]);
    assert.equal(mismatched.dialog.dataset.loadedThreadId, undefined);

    let finishFallback;
    let fallbackSignal;
    const departed = bind((url, signal) => {
        if (url.endsWith('?reply=12')) return response(404, {});
        fallbackSignal = signal;
        return new Promise(resolve => { finishFallback = resolve; });
    });
    await wait();
    assert.deepEqual(departed.urls, [endpoint + '?reply=12', endpoint]);
    departed.reset();
    assert.equal(fallbackSignal.aborted, true);
    finishFallback(response(200, rootData));
    await wait();
    assert.equal(departed.dialog.dataset.loadedThreadId, undefined);
});

test('user search shows the appropriate localized direct message or friend action', () => {
    const labels = {
        search_open_direct_message: 'Message direct',
        search_add_friend: 'Ajouter comme ami',
    };
    const context = createContext({
        appPath: (path) => `/discussion${path}`,
        uiText: (key) => labels[key],
        escapeHtml: (label) => label,
    });
    runInContext(users, context);

    const user = { formatted_user_number: '0000-0000-0000-0007' };
    assert.match(context.renderSearchResultAction(user), /Ajouter comme ami/);
    const direct = context.renderSearchResultAction({
        ...user,
        friendship_status: 'accepted',
        personal_chat_number: '0000-0000-0000-0008',
    });
    assert.match(direct, /Message direct/);
    assert.match(direct, /href="\/discussion\/c\/0000-0000-0000-0008"/);
});

test('browser API feedback uses catalog labels for codes in both languages', async () => {
    const app = readFileSync(new URL('../public_html/assets/js/app.js', import.meta.url), 'utf8');
    const functions = app.slice(app.indexOf('function uiText('), app.indexOf('function parseUtcTimestamp('));
    const cases = [
        ['fr', 'La pièce jointe est indisponible.', 'Impossible de supprimer la pièce jointe.', 'Une erreur est survenue.'],
        ['en', 'Attachment unavailable.', 'Unable to delete the attachment.', 'An error occurred.'],
    ];
    for (const [language, unavailable, fallback, unexpected] of cases) {
        const window = { CAUSETTE_UI: { language, labels: {
            attachment_unavailable: unavailable,
            failed_to_delete_attachment: fallback,
            unexpected_error: unexpected,
        } } };
        const context = createContext({ window });
        runInContext(functions, context);
        assert.equal(context.uiActionError('attachment_unavailable', 'failed_to_delete_attachment'), unavailable);
        assert.equal(context.uiActionError('new_unmapped_error', 'failed_to_delete_attachment'), fallback);
        assert.equal(context.uiActionError('A server diagnostic in the wrong language', 'failed_to_delete_attachment'), fallback);
        assert.equal(context.uiText('missing_translation_key'), unexpected);
    }
});
