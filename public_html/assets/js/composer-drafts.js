const composerDrafts = new Map();
const composerDraftsByInput = new WeakMap();
let activeComposerDraft = null;

function bindComposerDraft(input, chat, accountId) {
    if (!input || !chat?.id || !accountId) return;
    const key = `${accountId}:${chat.id}`;
    const draft = composerDrafts.get(key) || {
        key, accountId, url: appPath(`/api/chat/${chat.id}/draft`),
        text: '', revision: null, pending: false, sent: null, sending: 0,
        remote: null, error: false, accountChanged: false, inFlight: false, timer: null, input: null,
    };
    composerDrafts.set(key, draft);
    activeComposerDraft = draft;
    draft.input = input;
    input.value = draft.text;
    composerDraftsByInput.set(input, draft);
    input.addEventListener('input', () => {
        if (draft.input !== input || draft.accountChanged || input.value === draft.text) return;
        changeComposerDraft(draft, input.value);
        draft.timer = setTimeout(() => {
            draft.timer = null;
            void syncComposerDraft(draft);
        }, 650);
    });
    document.getElementById('draft-sync-retry')?.addEventListener('click', () => {
        draft.remote = null;
        void syncComposerDraft(draft);
    });
    document.getElementById('draft-sync-use-remote')?.addEventListener('click', () => {
        if (draft.remote !== null) acceptComposerDraft(draft, draft.remote);
    });
    renderComposerDraftStatus(draft);
    void syncComposerDraft(draft);
}

function changeComposerDraft(draft, text, sent = null) {
    clearTimeout(draft.timer);
    draft.timer = null;
    draft.text = text;
    draft.pending = true;
    draft.sent = sent;
}

function unbindComposerDraft() {
    const draft = activeComposerDraft;
    if (!draft) return;
    activeComposerDraft = null;
    draft.input = null;
    if (draft.pending) {
        clearTimeout(draft.timer);
        draft.timer = null;
        void syncComposerDraft(draft);
    }
    releaseComposerDraft(draft);
}

function releaseComposerDraft(draft) {
    if (!draft.input && !draft.pending && !draft.sending && !draft.inFlight) composerDrafts.delete(draft.key);
}

function beginComposerDraftSend(input, text) {
    const draft = composerDraftsByInput.get(input);
    if (!draft) return () => {};
    draft.sending++;
    return sent => {
        draft.sending--;
        if (sent) clearSentComposerDraft(input, text);
        releaseComposerDraft(draft);
    };
}

function clearSentComposerDraft(input, sentText) {
    const draft = composerDraftsByInput.get(input);
    if (!draft || !sentText || sentText !== draft.text) return;
    if (draft.remote !== null) {
        acceptComposerDraft(draft, draft.remote);
        return;
    }
    changeComposerDraft(draft, '', sentText);
    if (draft.input) draft.input.value = '';
    void syncComposerDraft(draft);
}

function acceptComposerDraft(draft, text) {
    draft.text = text;
    draft.pending = false;
    draft.sent = null;
    draft.remote = null;
    if (draft.input && draft.input.value !== text) draft.input.value = text;
    renderComposerDraftStatus(draft);
}

function renderComposerDraftStatus(draft) {
    if (draft !== activeComposerDraft) return;
    const notice = document.getElementById('draft-sync-notice');
    if (!notice) return;
    const conflict = draft.remote !== null;
    notice.classList.toggle('hidden', !conflict && !draft.error);
    notice.querySelector('[data-draft-conflict]').classList.toggle('hidden', !conflict);
    notice.querySelector('[data-draft-error]').classList.toggle('hidden', conflict || !draft.error || draft.accountChanged);
    notice.querySelector('[data-draft-account-changed]').classList.toggle('hidden', !draft.accountChanged);
    notice.querySelector('[data-draft-reload]').classList.toggle('hidden', !draft.accountChanged);
    notice.querySelector('#draft-sync-retry').classList.toggle('hidden', draft.accountChanged);
    notice.querySelector('[data-draft-retry-label]').classList.toggle('hidden', conflict);
    notice.querySelector('[data-draft-replace-label]').classList.toggle('hidden', !conflict);
    notice.querySelector('#draft-sync-use-remote').classList.toggle('hidden', !conflict);
}

async function syncComposerDraft(draft, keepalive = false) {
    if (draft.accountChanged || draft.inFlight || draft.remote !== null || (keepalive && draft.revision === null)) return;
    clearTimeout(draft.timer);
    draft.timer = null;
    const writing = draft.pending && draft.revision !== null;
    const text = draft.text;
    const options = {
        headers: {
            Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
            'X-Causette-Draft-Account': String(draft.accountId),
        },
        signal: AbortSignal.timeout(8000),
    };
    if (writing) {
        options.method = 'POST';
        options.keepalive = keepalive;
        options.body = new FormData();
        options.body.set('csrf_token', getCsrfToken());
        options.body.set('text', text);
        options.body.set('revision', String(draft.revision));
    }
    draft.inFlight = true;
    try {
        const response = await fetch(draft.url, options);
        const conflict = writing && response.status === 409;
        const result = response.ok || conflict || response.status === 403 ? await response.json() : null;
        if (response.status === 403 && result?.error === 'draft_account_changed') {
            draft.accountChanged = true;
            draft.error = true;
            acceptComposerDraft(draft, '');
            return;
        }
        if (typeof result?.text !== 'string' || !Number.isSafeInteger(result.revision) || result.revision < 0) {
            throw new Error('Draft synchronization failed');
        }
        draft.revision = result.revision;
        draft.error = false;
        const savedCurrentText = writing && !conflict && draft.text === text;
        const currentTextMatches = draft.text === result.text && (writing || draft.sent === null);
        if (!draft.pending || savedCurrentText || currentTextMatches) {
            acceptComposerDraft(draft, result.text);
        } else if ((conflict && result.text !== text) || (!writing && result.text !== '' && result.text !== draft.sent)) {
            // A send can clear its own draft without replacing another device's edit.
            if (draft.sent) acceptComposerDraft(draft, result.text);
            else draft.remote = result.text;
        }
    } catch {
        draft.error = true;
    } finally {
        draft.inFlight = false;
        renderComposerDraftStatus(draft);
        releaseComposerDraft(draft);
    }
    if (draft.pending && draft.remote === null && !draft.error && draft.timer === null) {
        void syncComposerDraft(draft, keepalive);
    }
}

function bindComposerDraftLifecycle() {
    registerRouteLifecycleHook('before', unbindComposerDraft);
    const refresh = () => {
        if (activeComposerDraft && document.visibilityState === 'visible') {
            void syncComposerDraft(activeComposerDraft);
        }
    };
    window.addEventListener('focus', refresh);
    window.addEventListener('pageshow', refresh);
    window.addEventListener('online', refresh);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refresh();
        else if (activeComposerDraft?.pending) void syncComposerDraft(activeComposerDraft, true);
    });
    window.addEventListener('pagehide', () => {
        for (const draft of composerDrafts.values()) {
            if (draft.pending) void syncComposerDraft(draft, true);
        }
    });
}
