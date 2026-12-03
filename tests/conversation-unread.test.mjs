import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const source = readFileSync(new URL('../public_html/assets/js/chat.js', import.meta.url), 'utf8');

test('a manual unread mark is sent with CSRF and appears in the unread filter at zero unread messages', async () => {
    const calls = [];
    const context = createContext({
        postForm: async (route, form) => {
            calls.push([route, form.csrf_token, form.chat_id]);
            return { manually_unread: true };
        },
        getCsrfToken: () => 'fixture-csrf-token',
        uiText: key => key,
        showToast() {},
    });
    runInContext(source.slice(source.indexOf('const SIDEBAR_CUSTOM_MAX_ITEMS'), source.indexOf('let groupCreationInFlight')), context);
    runInContext(`sidebarMode = 'unread'; sidebarChatsCache = [
        {id: 42, chat_number: '00042', unread_count: 0, manually_unread: false},
        {id: 43, chat_number: '00043', unread_count: 0, manually_unread: false},
        {id: 44, chat_number: '00044', unread_count: 2, manually_unread: false},
    ];`, context);
    context.updateSidebarModeButtons = () => {};
    context.renderSidebarList = () => {};
    assert.equal(runInContext('getVisibleSidebarChats().map(chat => chat.id).join()', context), '44');
    await context.markConversationUnread(42);
    assert.deepEqual(calls, [['/api/chats/unread', 'fixture-csrf-token', 42]]);
    assert.equal(runInContext('getVisibleSidebarChats().map(chat => chat.id).join()', context), '42,44');
});

test('a sidebar response started before the unread action cannot clear its marker', async () => {
    let finishFetch;
    const context = createContext({
        postForm: async () => ({manually_unread: true}),
        fetch: () => new Promise(resolve => { finishFetch = resolve; }),
        appPath: path => path,
        getCsrfToken: () => 'fixture',
        uiText: String,
        showToast() {},
    });
    runInContext(source.slice(source.indexOf('const SIDEBAR_CUSTOM_MAX_ITEMS'), source.indexOf('let groupCreationInFlight')), context);
    runInContext(`sidebarMode = 'unread'; sidebarCustomConfigLoaded = true; sidebarModeInitialized = true;
        sidebarChatsCache = [{id: 42, chat_number: '00042', unread_count: 0, manually_unread: false}];`, context);
    context.getSidebarElements = () => ({list: {}});
    context.bindSidebarControls = () => {};
    context.renderSidebarCustomTypeahead = () => {};
    context.updateSidebarModeButtons = () => {};
    context.renderSidebarList = () => {};
    const refresh = context.loadSidebarChats();
    await context.markConversationUnread(42);
    finishFetch({json: async () => ({chats: [{id: 42, chat_number: '00042', unread_count: 0, manually_unread: false}]})});
    await refresh;
    assert.equal(runInContext('getVisibleSidebarChats().map(chat => chat.id).join()', context), '42');
});
