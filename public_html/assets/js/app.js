const documentScriptNonce = document.currentScript?.nonce;
let currentChat = null;
let currentUserId = Number(window.CURRENT_USER_ID || 0) || null;
let localStream = null;
let screenStream = null;
let currentCallId = null;
let isMuted = false;
let isVideoEnabled = false;
let isScreenSharing = false;
let callOverlayMode = 'full';   // 'full' | 'half' | 'hidden'
let localPipMode = 'screen-main'; // 'screen-main' | 'webcam-main'
let localCameraStartedAtMs = 0;
let localScreenShareStartedAtMs = 0;
let remoteHasVideo = false;
let remoteIsScreenSharing = false;
let remoteSpotlighted = false;
let callParticipantsPanelOpen = true;
let localUsername = String(window.CURRENT_USERNAME || '');
let peerUsername = '';
let lastTypingPingAt = 0;
let typingStopTimeoutId = null;
let typingActive = false;
let seenNotificationIds = new Set();
let toastHistory = [];
const MAX_TOAST_HISTORY = 50;
let toastHistoryNextId = 1;
let toastExpirySweepTimeoutId = null;
const activeToastPopups = new Map();
let unreadNotificationCount = 0;
let baseDocumentTitle = '';
let openMojiByKey = new Map();
let openMojiCatalog = [];
let openMojiMetadataByKey = null;
let selectedPresenceStatus = 'online';
let pendingAttachments = [];
let chatCallStatusInFlight = false;
let callRingingAudio = null;
let callRingingDirection = null;
let lastIncomingCallAlertId = 0;
let hadCallPeerConnected = false;
let peerConnection = null;
let isCallOfferer = false;
let appliedPeerIceCandidatesCount = 0;
let callSignalPollInterval = null;
let callSignalPollFastMode = false;
let callSignalPollFastModeTimeout = null;
let peerAnswerApplied = false;
let peerOfferApplied = false;
let lastAppliedOfferSdp = null;
let lastAppliedAnswerSdp = null;
let initialSignalingComplete = false;
let declinedCallId = 0;
let callPeerConnections = new Map();
let callPeerStates = new Map();
let callSignalCursor = 0;
let remoteAudioElements = new Map();
let activeRemotePeerId = 0;
let selfFocusPreferredPrimaryType = '';
let latestChatCallId = 0;
let globalCallContext = null;
let callRestoreInFlight = false;
let globalCallStatusPollInterval = null;
let leftAloneCallEndTimeout = null;
let callDurationTickInterval = null;
let callDurationStartedAtMs = 0;
let callDurationBarState = null;
let openAdminUserMenuId = 0;
const REPORT_REASON_MAX_LENGTH = 200;
const NOTIFICATION_SOUND_FILE_BY_BUCKET = {
    poke: appPath('/assets/sounds/poke.wav'),
    new_message: appPath('/assets/sounds/newmessage.wav'),
    call: appPath('/assets/sounds/callringing.wav'),
    other: appPath('/assets/sounds/notification.wav')
};
const notificationSoundAudioByBucket = new Map();

const MESSAGE_SCROLL_BOTTOM_THRESHOLD_PX = 72;
const CHAT_STATUS_DOT_CLASSES = ['bg-emerald-500', 'bg-amber-500', 'bg-red-500', 'bg-sky-500', 'bg-zinc-500'];
let lastPresenceInteraction = Date.now();
let systemPresenceIdle = false;
const CHAT_STATUS_FALLBACK_POLL_MS = 15000;
let lastPersonalStatusFallbackAt = 0;
let personalStatusFallbackInFlight = false;
let pendingUnfriendUserId = 0;
let pendingReportTargetType = '';
let pendingReportTargetId = 0;
let pendingAdminUserAction = null;
let pendingProfilePostDeleteId = 0;
const TIMEZONE_PROMPT_SESSION_KEY_PREFIX = 'timezone_prompt_seen_';

const EMOJI_KEYWORD_RULES = [
    { pattern: /^1F1E[6-9A-F]-1F1E[6-9A-F]$/i, keywords: ['flag', 'country'] },
    { pattern: /^1F44D/i, keywords: ['thumbs up', 'like', 'approve'] },
    { pattern: /^1F44E/i, keywords: ['thumbs down', 'dislike'] },
    { pattern: /^1F44F/i, keywords: ['clap', 'applause'] },
    { pattern: /^2764/i, keywords: ['heart', 'love'] },
    { pattern: /^1F4A9/i, keywords: ['poop'] },
    { pattern: /^1F525/i, keywords: ['fire', 'lit', 'hot'] },
    { pattern: /^1F389/i, keywords: ['party', 'celebration', 'confetti'] },
    { pattern: /^1F4AF/i, keywords: ['hundred', '100', 'perfect'] },
    { pattern: /^1F62D/i, keywords: ['cry', 'tears', 'sad'] },
    { pattern: /^1F621|^1F620/i, keywords: ['angry', 'mad'] },
    { pattern: /^1F62E|^1F631/i, keywords: ['surprised', 'shock'] },
    { pattern: /^1F680/i, keywords: ['rocket', 'launch'] }
];

function getCsrfToken() {
    return window.CSRF_TOKEN || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

let versionUpdateDetected = false;
let chatPollIntervalId = null;
let sidebarPollIntervalId = null;
let notificationPollIntervalId = null;
let typingBeforeUnloadBound = false;
let clientNavigationBound = false;
let clientNavigation = null;
let currentClientRenderedUrl = '';
const groupMessagePreviews = new Map();
const GROUP_PREVIEW_LIMIT = 8;
const GROUP_PREVIEW_MAX_AGE_MS = 5 * 60 * 1000;
let serverConnectionOutage = null;
let serverConnectionRequestSequence = 0;
let lastSuccessfulServerRequest = 0;
let serverConnectionOverlayControlsBound = false;
let serverConnectionEventsBound = false;
let shellPollingPausedForConnectionLoss = false;
const SERVER_CONNECTION_GRACE_MS = 10000;
const SERVER_CONNECTION_FIRST_PROBE_MS = 1000;
const SERVER_CONNECTION_GRACE_RETRY_MS = 2000;
const SERVER_CONNECTION_PROBE_TIMEOUT_MS = 4000;
const SERVER_CONNECTION_RETRY_MS = 15000;
const beforeRouteChangeHooks = new Set();
const afterRouteChangeHooks = new Set();
let topProgressActiveLoads = 0;
let topProgressValue = 0;
let topProgressTrickleIntervalId = null;
let topProgressHideTimeoutId = null;
const SEARCH_PROGRESS_DELAY_MS = 400;

function isTopProgressEnabled() {
    return window.TOP_LOADING_BAR_ENABLED !== false;
}

function applyTopProgressPreference() {
    const bar = document.getElementById('app-top-progress');
    if (!bar) return;

    if (!isTopProgressEnabled()) {
        stopTopProgressTrickle();
        topProgressActiveLoads = 0;
        topProgressValue = 0;
        if (topProgressHideTimeoutId) {
            clearTimeout(topProgressHideTimeoutId);
            topProgressHideTimeoutId = null;
        }
        bar.dataset.loading = '0';
        bar.style.display = 'none';
        return;
    }

    bar.style.display = '';
}

function getTopProgressElements() {
    if (!isTopProgressEnabled()) return null;

    const bar = document.getElementById('app-top-progress');
    const fill = document.getElementById('app-top-progress-fill');
    if (!bar || !fill) return null;
    return { bar, fill };
}

function setTopProgressValue(nextValue) {
    const elements = getTopProgressElements();
    if (!elements) return;

    topProgressValue = Math.max(0, Math.min(1, Number(nextValue) || 0));
    elements.fill.style.width = `${Math.round(topProgressValue * 1000) / 10}%`;
}

function stopTopProgressTrickle() {
    if (!topProgressTrickleIntervalId) return;
    clearInterval(topProgressTrickleIntervalId);
    topProgressTrickleIntervalId = null;
}

function startTopProgressTrickle() {
    if (topProgressTrickleIntervalId) return;

    topProgressTrickleIntervalId = setInterval(() => {
        if (topProgressActiveLoads <= 0) return;
        if (topProgressValue >= 0.92) return;

        const remaining = 1 - topProgressValue;
        const step = Math.max(0.005, remaining * 0.08);
        setTopProgressValue(Math.min(0.92, topProgressValue + step));
    }, 160);
}

function startTopProgressLoad() {
    const elements = getTopProgressElements();
    if (!elements) return;

    if (topProgressHideTimeoutId) {
        clearTimeout(topProgressHideTimeoutId);
        topProgressHideTimeoutId = null;
    }

    topProgressActiveLoads += 1;
    elements.bar.dataset.loading = '1';

    if (topProgressValue < 0.08) {
        setTopProgressValue(0.08);
    }

    startTopProgressTrickle();
}

function finishTopProgressLoad(force = false) {
    const elements = getTopProgressElements();
    if (!elements) return;

    if (force) {
        topProgressActiveLoads = 0;
    } else {
        topProgressActiveLoads = Math.max(0, topProgressActiveLoads - 1);
    }

    if (topProgressActiveLoads > 0) return;

    stopTopProgressTrickle();
    setTopProgressValue(1);

    if (topProgressHideTimeoutId) {
        clearTimeout(topProgressHideTimeoutId);
    }

    topProgressHideTimeoutId = setTimeout(() => {
        elements.bar.dataset.loading = '0';
        setTopProgressValue(0);
        topProgressHideTimeoutId = null;
    }, 180);
}

function showVersionUpdateOverlay() {
    if (versionUpdateDetected) return;
    versionUpdateDetected = true;
    const overlay = document.getElementById('version-update-overlay');
    if (overlay) {
        overlay.classList.remove('hidden');
    }
}

function isServerConnectionOverlayEnabled() {
    return Boolean(window.CURRENT_USER_ID) && Boolean(document.getElementById('server-connection-overlay'));
}

function isLikelyServerConnectionError(error) {
    if (!error) return false;
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return true;

    const message = String(error?.message || '');
    if (!message) return false;

    return /failed to fetch|networkerror|load failed|internet disconnected|fetch/i.test(message);
}

function pauseShellPollingForConnectionLoss() {
    clearInterval(chatPollIntervalId);
    clearInterval(sidebarPollIntervalId);
    clearInterval(notificationPollIntervalId);
    chatPollIntervalId = sidebarPollIntervalId = notificationPollIntervalId = null;
    shellPollingPausedForConnectionLoss = true;
}

function startShellPolling() {
    if (serverConnectionOutage) return;
    if (!notificationPollIntervalId && document.getElementById('notification-history-button')) {
        notificationPollIntervalId = setInterval(() => {
            if (!clientNavigation) fetchNotifications().catch(() => {});
        }, 5000);
    }

    if (!sidebarPollIntervalId) {
        sidebarPollIntervalId = setInterval(() => {
            if (!clientNavigation) loadSidebarChats().catch(() => {});
        }, 5000);
    }
}

function startChatPolling() {
    if (serverConnectionOutage || chatPollIntervalId || !document.getElementById('messages')) return;
    chatPollIntervalId = setInterval(() => {
        if (!clientNavigation) pollMessages({ background: true }).catch(() => {});
    }, 3000);
}

function resumeShellPollingAfterConnectionLoss() {
    if (!shellPollingPausedForConnectionLoss || !isServerConnectionOverlayEnabled()) return;
    startChatPolling();
    startShellPolling();
    shellPollingPausedForConnectionLoss = false;
}

function setServerConnectionPanel(id, visible) {
    const panel = document.getElementById(id);
    panel?.classList.toggle('hidden', !visible);
    panel?.setAttribute('aria-hidden', String(!visible));
}

function scheduleServerConnectionRetry(outage, delay) {
    outage.retryTimer = setTimeout(() => {
        outage.retryTimer = null;
        attemptServerConnectionRecovery().catch(() => {});
    }, delay);
}

function beginServerConnectionRecovery() {
    if (serverConnectionOutage || !isServerConnectionOverlayEnabled()) return;

    const outage = { startedAfterRequest: serverConnectionRequestSequence, alertTimer: null, retryTimer: null, probe: null };
    serverConnectionOutage = outage;
    setServerConnectionPanel('server-connection-loading', true);
    pauseShellPollingForConnectionLoss();
    outage.alertTimer = setTimeout(() => {
        outage.alertTimer = null;
        setServerConnectionPanel('server-connection-loading', false);
        setServerConnectionPanel('server-connection-overlay', true);
    }, SERVER_CONNECTION_GRACE_MS);
    scheduleServerConnectionRetry(outage, SERVER_CONNECTION_FIRST_PROBE_MS);
}

function handleServerConnectionSuccess(requestId) {
    const outage = serverConnectionOutage;
    if (outage && requestId <= outage.startedAfterRequest) return;
    lastSuccessfulServerRequest = Math.max(lastSuccessfulServerRequest, requestId);
    if (!outage) return;

    serverConnectionOutage = null;
    clearTimeout(outage.alertTimer);
    clearTimeout(outage.retryTimer);
    outage.probe?.abort();
    setServerConnectionPanel('server-connection-loading', false);
    setServerConnectionPanel('server-connection-overlay', false);
    resumeShellPollingAfterConnectionLoss();

    if (document.getElementById('messages')) {
        pollMessages({ scrollMode: 'preserve' }).catch(() => {});
    }

    if (document.getElementById('notification-history-button')) {
        fetchNotifications().catch(() => {});
    }

    loadSidebarChats().catch(() => {});
}

function registerServerConnectionFailure(error, requestId) {
    if (requestId > lastSuccessfulServerRequest && error?.name !== 'AbortError' && isLikelyServerConnectionError(error)) {
        beginServerConnectionRecovery();
    }
}

async function attemptServerConnectionRecovery() {
    const outage = serverConnectionOutage;
    if (!outage || outage.probe) return;

    clearTimeout(outage.retryTimer);
    outage.retryTimer = null;
    const probe = new AbortController();
    outage.probe = probe;
    const timeout = setTimeout(() => probe.abort(), SERVER_CONNECTION_PROBE_TIMEOUT_MS);
    try {
        await fetch(appPath('/api/notifications/recent'), {
            method: 'GET',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            cache: 'no-store',
            signal: probe.signal
        });
    } catch {
        // The current outage remains open and schedules another probe below.
    } finally {
        clearTimeout(timeout);
        outage.probe = null;
        if (serverConnectionOutage === outage) {
            scheduleServerConnectionRetry(outage, outage.alertTimer === null
                ? SERVER_CONNECTION_RETRY_MS : SERVER_CONNECTION_GRACE_RETRY_MS);
        }
    }
}

function bindServerConnectionOverlayControls() {
    if (serverConnectionOverlayControlsBound) return;
    serverConnectionOverlayControlsBound = true;

    const retryButton = document.getElementById('server-connection-retry');
    if (!retryButton) return;

    retryButton.addEventListener('click', () => attemptServerConnectionRecovery().catch(() => {}));
}

function bindServerConnectionEvents() {
    if (serverConnectionEventsBound) return;
    if (!isServerConnectionOverlayEnabled()) return;
    serverConnectionEventsBound = true;

    window.addEventListener('offline', beginServerConnectionRecovery);

    window.addEventListener('online', () => {
        attemptServerConnectionRecovery().catch(() => {});
    });
}

function appFetchRoute(input) {
    try {
        const target = new URL(input?.url ?? input, window.location.href);
        return target.origin === window.location.origin ? appRoute(target.pathname) : null;
    } catch {
        return null;
    }
}

function isSearchProgressRequest(input, options, route) {
    return isTopProgressEnabled()
        && (route === '/api/messages/search' || route === '/api/posts/search')
        && String(options?.method ?? input?.method ?? 'GET').toUpperCase() === 'GET';
}

function isLiveAppRequest(route) {
    // These local assets may be served from a browser cache during an outage.
    return route !== null && !/^\/(?:assets|emojis|fonts)\//.test(route) && route !== '/service-worker.js';
}

function shouldSendIdlePresence(route) {
    return window.CURRENT_USER_ID && route?.startsWith('/api/')
        && (systemPresenceIdle || Date.now() - lastPresenceInteraction >= 60000);
}

function handleLiveAppResponse(requestId, status, serverVersion) {
    if (!requestId) return;
    if (![0, 502, 503, 504].includes(status)) {
        handleServerConnectionSuccess(requestId);
    }
    if (!versionUpdateDetected && serverVersion && window.APP_VERSION && serverVersion !== window.APP_VERSION) {
        showVersionUpdateOverlay();
    }
}

function uploadMultipart(path, data, onProgress, signal) {
    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(signal.reason);
            return;
        }

        const url = appPath(path);
        const route = appFetchRoute(url);
        const requestId = isLiveAppRequest(route) ? ++serverConnectionRequestSequence : 0;
        const request = new XMLHttpRequest();
        const cancel = () => request.abort();
        request.upload.addEventListener('progress', (event) => {
            onProgress?.(event.lengthComputable && event.total > 0 ? Math.min(1, event.loaded / event.total) : null);
        });
        request.upload.addEventListener('load', () => onProgress?.(1, true));
        request.addEventListener('load', () => {
            handleLiveAppResponse(requestId, request.status, request.getResponseHeader('X-App-Version'));
            resolve({ status: request.status, text: request.responseText });
        });
        request.addEventListener('error', () => {
            const error = new TypeError('Multipart upload failed');
            if (requestId) registerServerConnectionFailure(error, requestId);
            reject(error);
        });
        request.addEventListener('abort', () => reject(signal?.reason ?? new DOMException('Upload aborted', 'AbortError')));
        request.addEventListener('loadend', () => signal?.removeEventListener('abort', cancel));
        request.open('POST', url);
        if (shouldSendIdlePresence(route)) request.setRequestHeader('X-Causette-Presence', 'idle');
        signal?.addEventListener('abort', cancel, { once: true });
        request.send(data);
    });
}

(function() {
    const _fetch = window.fetch;
    window.fetch = async function(...args) {
        const [input, options] = args;
        const route = appFetchRoute(input);
        const requestId = isLiveAppRequest(route) ? ++serverConnectionRequestSequence : 0;
        let progressShown = false;
        let progressTimer = null;
        if (isSearchProgressRequest(input, options, route)) {
            progressTimer = setTimeout(() => {
                progressShown = isTopProgressEnabled();
                if (progressShown) startTopProgressLoad();
            }, SEARCH_PROGRESS_DELAY_MS);
        }
        try {
            if (shouldSendIdlePresence(route)) {
                const headers = new Headers(options?.headers ?? input?.headers);
                headers.set('X-Causette-Presence', 'idle');
                args[1] = { ...options, headers };
            }
            const response = await _fetch.apply(this, args);
            if (requestId) handleLiveAppResponse(requestId, response.status, response.headers.get('X-App-Version'));
            return response;
        } catch (error) {
            if (requestId) registerServerConnectionFailure(error, requestId);
            throw error;
        } finally {
            if (progressTimer !== null) clearTimeout(progressTimer);
            if (progressShown) finishTopProgressLoad();
        }
    };
})();

function registerRouteLifecycleHook(type, callback) {
    if (typeof callback !== 'function') return;

    const hooks = type === 'before' ? beforeRouteChangeHooks : type === 'after' ? afterRouteChangeHooks : null;
    if (!hooks) return;
    hooks.add(callback);
    return () => hooks.delete(callback);
}

function runRouteLifecycleHooks(type, detail = {}) {
    const hooks = type === 'before' ? beforeRouteChangeHooks : afterRouteChangeHooks;
    hooks.forEach((hook) => {
        try {
            hook(detail);
        } catch {
        }
    });

    document.dispatchEvent(new CustomEvent(`prologue:route-${type}`, { detail }));
}

function clearRouteScopedState() {
    if (chatPollIntervalId) {
        clearInterval(chatPollIntervalId);
        chatPollIntervalId = null;
    }

    if (typeof messageInteractionHandlersBound !== 'undefined') {
        messageInteractionHandlersBound = false;
    }
}

function appPath(path) {
    const basePath = window.CAUSETTE_BASE_PATH || '';
    if (!basePath || typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//')) {
        return path;
    }

    // Callers pass app-relative routes. Resolved links go directly to navigateApp.
    return basePath + path;
}

function appRoute(pathname) {
    const basePath = window.CAUSETTE_BASE_PATH || '';
    if (!basePath) return pathname;
    if (pathname === basePath) return '/';
    return pathname.startsWith(basePath + '/') ? pathname.slice(basePath.length) : null;
}

function shouldHandleClientNavigationForUrl(targetUrl) {
    if (!window.CURRENT_USER_ID) return false;
    if (targetUrl.origin !== window.location.origin) return false;
    if (targetUrl.searchParams.has('lang')) return false;

    const pathname = appRoute(targetUrl.pathname);
    if (pathname === null) return false;
    const blockedPrefixes = [
        '/auth', '/install', '/update', '/login', '/register', '/forgot-password', '/reset-password', '/credential-upgrade',
    ];
    if (blockedPrefixes.some((prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`))) {
        return false;
    }

    return true;
}

function groupPreviewKey(url) {
    const route = appRoute(url.pathname);
    return !url.search && !url.hash && /^\/c\/\d{4}(?:-\d{4}){3}$/.test(route) ? url.pathname : null;
}

function rememberGroupPreview(url) {
    const key = groupPreviewKey(url);
    if (!key) return;
    const chat = document.getElementById('chat-view');
    const viewer = String(window.CURRENT_USER_ID);
    groupMessagePreviews.delete(key);
    if (chat?.dataset.chatType !== 'group' || chat.dataset.isGroupMember !== '1'
        || chat.dataset.currentUserId !== viewer || formatNumber(chat.dataset.chatNumber) !== key.split('/').at(-1)) return;

    groupMessagePreviews.set(key, { viewer, capturedAt: Date.now() });
    if (groupMessagePreviews.size > GROUP_PREVIEW_LIMIT) {
        groupMessagePreviews.delete(groupMessagePreviews.keys().next().value);
    }
}

async function showAuthorizedGroupPreview(navigation, targetUrl) {
    const key = groupPreviewKey(targetUrl);
    const snapshot = groupMessagePreviews.get(key);
    if (!snapshot) return;
    if (Date.now() - snapshot.capturedAt > GROUP_PREVIEW_MAX_AGE_MS || snapshot.viewer !== String(window.CURRENT_USER_ID)) {
        groupMessagePreviews.delete(key);
        return;
    }
    try {
        const response = await fetch(key, {
            mode: 'same-origin', cache: 'no-store', redirect: 'manual', signal: navigation.controller.signal,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Causette-View': 'group-access' },
        });
        if (clientNavigation !== navigation || navigation.controller.signal.aborted) return;
        if (response.status !== 200 || response.headers.get('X-Causette-Group-Viewer') !== snapshot.viewer) {
            groupMessagePreviews.delete(key);
            return;
        }
        const { title, rows } = await response.json();
        if (clientNavigation !== navigation || navigation.controller.signal.aborted) return;
        const main = document.getElementById('app-main-content');
        if (!main || versionUpdateDetected || typeof title !== 'string' || !Array.isArray(rows) || rows.length === 0) return;

        // Both responses are current. Controls and resources come from the full view.
        const preview = document.createElement('section');
        preview.className = 'group-message-preview flex flex-1 min-h-0 flex-col';
        const heading = document.createElement('h2');
        heading.className = 'h-16 shrink-0 border-b border-zinc-800 flex items-center px-6 font-semibold';
        heading.textContent = title;
        const timeline = document.createElement('div');
        timeline.className = 'group-preview-timeline flex-1 min-h-0 p-6 overflow-y-auto';
        for (const row of rows) {
            const item = document.createElement('div');
            item.className = row.author ? 'mt-4' : 'mt-1';
            if (row.author) {
                const author = document.createElement('bdi');
                author.className = 'text-sm font-bold causette-accent';
                author.textContent = row.author;
                item.append(author);
            }
            const message = document.createElement('div');
            message.className = 'message-text whitespace-pre-wrap text-zinc-200';
            message.textContent = decodeStoredMentionsToPlainText(row.text);
            item.append(message);
            if (row.timestamp) {
                const time = document.createElement('div');
                time.className = 'text-xs text-zinc-500';
                time.textContent = formatCompactMessageTimestamp(row.timestamp);
                item.append(time);
            }
            timeline.append(item);
        }
        preview.append(heading, timeline);
        navigation.preview = preview;
        main.append(preview);
        main.classList.add('show-group-preview');
        timeline.scrollTop = timeline.scrollHeight;
        updateSidebarCurrentPage(targetUrl.pathname);
    } catch {
        // The full navigation can still succeed if the preview request fails.
    }
}

function closeGroupPreview(navigation, pathname) {
    const preview = navigation?.preview;
    if (!preview) return;
    preview.parentElement?.classList.remove('show-group-preview');
    preview.remove();
    navigation.preview = null;
    if (pathname) updateSidebarCurrentPage(pathname);
}

function replaceMainContentFromHtml(htmlText, policy, targetUrl, options = {}) {
    const responseNonce = policy?.match(/(?:^|;)\s*script-src\s+[^;]*?'nonce-([A-Za-z0-9+/]{32})'/)?.[1];
    if (!documentScriptNonce || !responseNonce) return false;

    const parser = new DOMParser();
    const nextDoc = parser.parseFromString(htmlText, 'text/html');
    const nextScripts = Array.from(nextDoc.querySelectorAll('script[data-app-script]'), (script) => script.getAttribute('src'));
    const currentScripts = Array.from(document.querySelectorAll('script[data-app-script]'), (script) => script.getAttribute('src'));
    if (nextDoc.documentElement.lang !== document.documentElement.lang ||
        nextDoc.documentElement.dataset.dateFormat !== document.documentElement.dataset.dateFormat ||
        nextDoc.documentElement.dataset.timeFormat !== document.documentElement.dataset.timeFormat ||
        nextScripts.length !== currentScripts.length ||
        nextScripts.some((url, index) => url !== currentScripts[index])) {
        return false;
    }
    const nextMain = nextDoc.getElementById('app-main-content') || nextDoc.querySelector('main');
    const currentMain = document.getElementById('app-main-content') || document.querySelector('main');
    if (!nextMain || !currentMain) {
        return false;
    }
    const nextChat = nextMain.querySelector('#chat-view');
    if (nextChat && nextChat.dataset.currentUserId !== String(window.CURRENT_USER_ID)) {
        groupMessagePreviews.clear();
        return false;
    }

    const pageScripts = [];
    for (const script of nextMain.querySelectorAll('script')) {
        // Only view scripts authorized by the fetched response may run after a document swap.
        if (script.nonce === responseNonce && script.hasAttribute('data-page-script') && !script.hasAttribute('src') && !script.hasAttribute('type')) {
            pageScripts.push(script);
        } else {
            script.remove();
        }
    }
    if (options.beforeReplace?.() === false) return false;
    currentMain.replaceWith(nextMain);
    for (const original of pageScripts) {
        const script = document.createElement('script');
        script.nonce = documentScriptNonce;
        script.textContent = original.textContent;
        original.replaceWith(script);
    }

    const nextTitle = String(nextDoc.querySelector('title')?.textContent || '').trim();
    if (nextTitle) {
        document.title = nextTitle;
    }

    if (options.updateHistory !== false && window.history && typeof window.history.pushState === 'function') {
        window.history.pushState({}, '', targetUrl.pathname + targetUrl.search + targetUrl.hash);
    }
    updateSidebarCurrentPage(targetUrl.pathname);

    return true;
}

function setNavigationStatus(targetUrl) {
    const main = document.getElementById('app-main-content');
    const status = document.getElementById('app-route-status');
    if (targetUrl) {
        main?.setAttribute('aria-busy', 'true');
        if (status) {
            status.textContent = appRoute(targetUrl.pathname)?.startsWith('/c/')
                ? status.dataset.chatLabel
                : status.dataset.pageLabel;
        }
    } else {
        main?.removeAttribute('aria-busy');
        if (status) status.textContent = '';
    }
}

async function navigateApp(url, options = {}) {
    const targetUrl = new URL(url, window.location.href);
    const renderedUrlString = String(currentClientRenderedUrl || (window.location.pathname + window.location.search + window.location.hash));
    const currentUrl = new URL(renderedUrlString, window.location.origin);
    const source = options.source || 'navigate';
    const updateHistory = options.updateHistory !== false;

    if (targetUrl.href === currentUrl.href && (!options.force || source === 'popstate')) {
        clientNavigation?.controller.abort();
        closeGroupPreview(clientNavigation, currentUrl.pathname);
        clientNavigation = null;
        setNavigationStatus(null);
        return true;
    }

    if (!shouldHandleClientNavigationForUrl(targetUrl)) {
        clientNavigation?.controller.abort();
        closeGroupPreview(clientNavigation, currentUrl.pathname);
        groupMessagePreviews.clear();
        window.location.href = targetUrl.href;
        return true;
    }

    if (clientNavigation?.url === targetUrl.href && clientNavigation.updateHistory === updateHistory) {
        return true;
    }

    clientNavigation?.controller.abort();
    closeGroupPreview(clientNavigation, currentUrl.pathname);
    if (targetUrl.href !== currentUrl.href) rememberGroupPreview(currentUrl);
    const controller = new AbortController();
    const navigation = { controller, url: targetUrl.href, updateHistory };
    clientNavigation = navigation;
    setNavigationStatus(targetUrl);
    const fromUrl = currentUrl.pathname + currentUrl.search + currentUrl.hash;
    const toUrl = targetUrl.pathname + targetUrl.search + targetUrl.hash;
    const detail = { from: fromUrl, to: toUrl, source };
    const keepCurrentView = () => {
        if (source === 'popstate') {
            window.history.replaceState(window.history.state, '', fromUrl);
        }
        const message = document.getElementById('app-route-status')?.dataset.errorLabel;
        if (message && !serverConnectionOutage) showToast(message, 'error');
        return false;
    };

    try {
        const headers = { 'X-Requested-With': 'XMLHttpRequest' };
        if (appRoute(targetUrl.pathname)?.startsWith('/c/')) {
            headers['X-Causette-View'] = 'main';
            if (targetUrl.href !== currentUrl.href) void showAuthorizedGroupPreview(navigation, targetUrl);
        }
        const response = await fetch(toUrl, {
            method: 'GET',
            mode: 'same-origin',
            signal: controller.signal,
            headers,
        });

        if (controller.signal.aborted) return true;
        if ([408, 429, 502, 503, 504].includes(response.status)) {
            return keepCurrentView();
        }
        if (!response.ok || response.redirected) {
            groupMessagePreviews.delete(groupPreviewKey(targetUrl));
            window.location.href = toUrl;
            return true;
        }

        const htmlText = await response.text();
        if (controller.signal.aborted) return true;
        const policy = response.headers.get('Content-Security-Policy');
        const swapped = replaceMainContentFromHtml(htmlText, policy, targetUrl, {
            updateHistory,
            beforeReplace() {
                closeGroupPreview(navigation);
                runRouteLifecycleHooks('before', detail);
                if (controller.signal.aborted) return false;
                clearRouteScopedState();
                return true;
            }
        });
        if (controller.signal.aborted) return true;
        if (!swapped) {
            window.location.href = toUrl;
            return true;
        }

        currentClientRenderedUrl = toUrl;
        init();
        currentClientRenderedUrl = window.location.pathname + window.location.search + window.location.hash;
        runRouteLifecycleHooks('after', detail);
        return true;
    } catch (error) {
        if (controller.signal.aborted) return true;
        if (isLikelyServerConnectionError(error)) {
            return keepCurrentView();
        }

        window.location.href = toUrl;
        return true;
    } finally {
        if (clientNavigation === navigation) {
            controller.abort();
            closeGroupPreview(navigation, currentUrl.pathname);
            clientNavigation = null;
            setNavigationStatus(null);
        }
    }
}

function bindClientNavigation() {
    if (clientNavigationBound) return;
    clientNavigationBound = true;

    window.addEventListener('pagehide', () => {
        clientNavigation?.controller.abort();
        closeGroupPreview(clientNavigation);
        groupMessagePreviews.clear();
    });

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented) return;
        if (event.button !== 0) return;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

        const anchor = event.target instanceof Element
            ? event.target.closest('a[href]')
            : null;
        if (!anchor) return;
        if (anchor.hasAttribute('download')) return;
        if (anchor.getAttribute('target') === '_blank') return;

        const href = anchor.getAttribute('href') || '';
        if (!href || href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:') || href.startsWith('javascript:')) {
            return;
        }

        const targetUrl = new URL(href, window.location.href);
        if (!shouldHandleClientNavigationForUrl(targetUrl)) return;

        event.preventDefault();
        navigateApp(targetUrl.pathname + targetUrl.search + targetUrl.hash, { source: 'click', updateHistory: true }).catch(() => {});
    });

    window.addEventListener('popstate', () => {
        const targetUrl = new URL(window.location.href);
        if (!shouldHandleClientNavigationForUrl(targetUrl)) {
            window.location.reload();
            return;
        }

        navigateApp(targetUrl.pathname + targetUrl.search + targetUrl.hash, { source: 'popstate', updateHistory: false, force: true }).catch(() => {
            window.location.reload();
        });
    });
}

async function reloadAppView(options = {}) {
    if (clientNavigation) return true;
    const targetUrl = window.location.pathname + window.location.search + window.location.hash;
    return navigateApp(targetUrl, {
        source: options.source || 'reload',
        updateHistory: false,
        force: true
    });
}

function normalizeChatType(type) {
    const value = String(type || '').trim().toLowerCase();
    if (value === 'dm') return 'personal';
    return value === 'group' ? 'group' : 'personal';
}

async function postForm(route, data, { timeoutMs } = {}) {
    if (versionUpdateDetected) return { success: false };

    const formData = new URLSearchParams();
    Object.entries(data).forEach(([k, v]) => formData.append(k, v));

    const res = await fetch(appPath(route), {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: formData.toString(),
        signal: timeoutMs ? AbortSignal.timeout(timeoutMs) : undefined,
    });

    if (timeoutMs && (res.status === 408 || res.status === 504)) {
        throw new DOMException('The request timed out.', 'TimeoutError');
    }
    const text = await res.text();
    try {
        return JSON.parse(text);
    } catch {
        return { success: res.ok, raw: text };
    }
}

function formatNumber(value) {
    const raw = String(value || '').replace(/\D/g, '').padStart(16, '0').slice(0, 16);
    return `${raw.slice(0, 4)}-${raw.slice(4, 8)}-${raw.slice(8, 12)}-${raw.slice(12, 16)}`;
}

function getProfileUrlByUserNumber(userNumber) {
    const rawUserNumber = String(userNumber || '').replace(/\D/g, '').slice(0, 16);
    if (!rawUserNumber) return '';
    return appPath(`/u/${formatNumber(rawUserNumber)}`);
}

function getProfileUrlForUser(user) {
    return getProfileUrlByUserNumber(user?.user_number || '');
}

function escapeHtml(value) {
    return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

const ONE_MINUTE_IN_MS = 60 * 1000;
let utcTimestampRefreshTimeoutId = null;
const timestampFormatters = new Map();

function uiText(key, parameters = {}) {
    const labels = window.CAUSETTE_UI?.labels;
    const label = Object.hasOwn(labels ?? {}, key) ? labels[key] : labels?.unexpected_error;
    return (typeof label === 'string' ? label : '').replace(/\{([a-z_]+)\}/g,
        (token, name) => Object.hasOwn(parameters, name) ? String(parameters[name]) : token);
}

function presenceLabel(status, fallback = 'offline') {
    const normalized = ['online', 'offline', 'busy', 'paused'].includes(status) ? status : fallback;
    return uiText(`presence_${normalized}`);
}

function uiLanguage() {
    return window.CAUSETTE_UI?.language || 'en';
}

function uiActionError(message, fallbackKey) {
    const labels = window.CAUSETTE_UI?.labels;
    const key = typeof message === 'string' && Object.hasOwn(labels ?? {}, message) ? message : fallbackKey;
    return uiText(key);
}

function parseUtcTimestamp(value) {
    const fullTimestamp = String(value ?? '').trim();
    if (!fullTimestamp) return null;

    const numericTimestampPattern = /^\d{10,13}$/;
    if (numericTimestampPattern.test(fullTimestamp)) {
        const numericTimestamp = Number(fullTimestamp);
        if (Number.isFinite(numericTimestamp)) {
            const normalizedMs = fullTimestamp.length <= 10 ? numericTimestamp * 1000 : numericTimestamp;
            const numericDate = new Date(normalizedMs);
            if (!isNaN(numericDate.getTime())) {
                return numericDate;
            }
        }
    }

    const hasExplicitTimezone = /(?:[zZ]|[+-]\d{2}:?\d{2})$/.test(fullTimestamp) || /\b(?:UTC|GMT)\b/i.test(fullTimestamp);
    if (hasExplicitTimezone) {
        const directlyParsedDate = new Date(fullTimestamp);
        if (!isNaN(directlyParsedDate.getTime())) {
            return directlyParsedDate;
        }
    }

    const parsedDate = new Date(fullTimestamp.replace(' ', 'T') + 'Z');
    if (!isNaN(parsedDate.getTime())) {
        return parsedDate;
    }

    const fallbackMatch = fullTimestamp.match(/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?:[ T]([0-9]{2}):([0-9]{2})(?::([0-9]{2}))?)?$/);
    if (!fallbackMatch) {
        return null;
    }

    const year = Number(fallbackMatch[1]);
    const month = Number(fallbackMatch[2]);
    const day = Number(fallbackMatch[3]);
    const hours = Number(fallbackMatch[4] || 0);
    const minutes = Number(fallbackMatch[5] || 0);
    const seconds = Number(fallbackMatch[6] || 0);

    if (
        !Number.isFinite(year)
        || month < 1
        || month > 12
        || day < 1
        || day > 31
        || hours < 0
        || hours > 23
        || minutes < 0
        || minutes > 59
        || seconds < 0
        || seconds > 59
    ) {
        return null;
    }

    return new Date(Date.UTC(year, month - 1, day, hours, minutes, seconds));
}

function formatCompactMessageTimestamp(value, { relative = true, dateOnly = false } = {}) {
    const fullTimestamp = String(value || '').trim();
    if (!fullTimestamp) return '';


    const date = parseUtcTimestamp(fullTimestamp);
    if (!date) return fullTimestamp;

    const diffFromNowMs = Date.now() - date.getTime();
    if (relative && !dateOnly && diffFromNowMs >= 0 && diffFromNowMs < ONE_MINUTE_IN_MS) {
        return uiText('just_now');
    }

    const local = new Date(date.getTime() + displayTimezoneOffset());
    const { dateFormat, timeFormat } = document.documentElement?.dataset ?? {};
    const twelveHours = timeFormat === '12h';
    if (dateFormat === 'dmy' || dateFormat === 'mdy' || dateFormat === 'ymd') {
        const twoDigits = (number) => String(number).padStart(2, '0');
        const day = twoDigits(local.getUTCDate());
        const month = twoDigits(local.getUTCMonth() + 1);
        const year = String(local.getUTCFullYear()).padStart(4, '0');
        const formattedDate = { dmy: day + '/' + month + '/' + year, mdy: month + '/' + day + '/' + year, ymd: year + '-' + month + '-' + day }[dateFormat];
        if (dateOnly) return formattedDate;
        return formattedDate + ' ' + formatTimelineClock(local);
    }

    const language = uiLanguage();
    const formatterKey = [language, dateOnly, twelveHours].join(':');
    if (!timestampFormatters.has(formatterKey)) {
        const options = { timeZone: 'UTC', year: 'numeric', month: 'short', day: 'numeric' };
        if (!dateOnly) {
            Object.assign(options, { hour: '2-digit', minute: '2-digit', hourCycle: twelveHours ? 'h12' : 'h23' });
        }
        timestampFormatters.set(formatterKey, new Intl.DateTimeFormat(language, options));
    }
    return timestampFormatters.get(formatterKey).format(local);
}

const DAY_IN_MS = 24 * 60 * ONE_MINUTE_IN_MS;

function displayTimezoneOffset() {
    const offset = String(window.USER_TIMEZONE || '').match(/^UTC([+-])(\d{1,2})(?::(\d{2}))?$/);
    return offset ? (offset[1] === '+' ? 1 : -1) * (Number(offset[2]) * 60 + Number(offset[3] || 0)) * ONE_MINUTE_IN_MS : 0;
}

function formatTimelineClock(date) {
    const twelveHours = document.documentElement?.dataset?.timeFormat === '12h';
    const hour = date.getUTCHours();
    const digits = (value) => String(value).padStart(2, '0');
    return `${digits(twelveHours ? hour % 12 || 12 : hour)}:${digits(date.getUTCMinutes())}`
        + (twelveHours ? (hour >= 12 ? ' PM' : ' AM') : '');
}

function formatTimelineTimestamp(value, previous = '', now = Date.now()) {
    const timestamp = parseUtcTimestamp(value);
    if (!timestamp) return String(value || '');
    const offset = displayTimezoneOffset();
    const local = timestamp.getTime() + offset;
    const day = Math.floor(local / DAY_IN_MS);
    const earlier = parseUtcTimestamp(previous);
    if (earlier && Math.floor((earlier.getTime() + offset) / DAY_IN_MS) === day
        && Math.abs(timestamp.getTime() - earlier.getTime()) <= ONE_MINUTE_IN_MS) return '';

    const age = Math.floor((now + offset) / DAY_IN_MS) - day;
    if (age < 0 || age >= 7) return formatCompactMessageTimestamp(value, { relative: false });
    const localDate = new Date(local);
    const labels = window.CAUSETTE_UI?.dates || {};
    const label = age === 0 ? labels.today || 'today' : age === 1 ? labels.yesterday || 'yesterday'
        : labels[`weekday_${localDate.getUTCDay() || 7}`] || '';
    return (labels.compact_date_time || '{date}, {time}').replace('{date}', () => label)
        .replace('{time}', () => formatTimelineClock(localDate));
}

function getUtcTimestampTargets(root = document) {
    if (!(root instanceof Element || root instanceof Document)) {
        return [];
    }

    const directMatch = root instanceof Element && root.matches('[data-utc]') ? [root] : [];
    return [...directMatch, ...root.querySelectorAll('[data-utc]')];
}

function scheduleUtcTimestampRefresh() {
    if (utcTimestampRefreshTimeoutId) {
        clearTimeout(utcTimestampRefreshTimeoutId);
        utcTimestampRefreshTimeoutId = null;
    }

    const now = Date.now();
    const localNow = now + displayTimezoneOffset();
    let nextRefreshDelay = document.querySelector('[data-timeline-time]')
        ? (Math.floor(localNow / DAY_IN_MS) + 1) * DAY_IN_MS - localNow : Infinity;

    document.querySelectorAll('[data-utc]').forEach((el) => {
        if (el.dataset.dateOnly !== undefined || el.dataset.timelineTime !== undefined) return;
        const date = parseUtcTimestamp(el.dataset.utc);
        if (!date) return;

        const elapsedMs = now - date.getTime();
        if (elapsedMs < 0 || elapsedMs >= ONE_MINUTE_IN_MS) {
            return;
        }

        const remainingMs = ONE_MINUTE_IN_MS - elapsedMs;
        if (remainingMs < nextRefreshDelay) {
            nextRefreshDelay = remainingMs;
        }
    });

    if (!Number.isFinite(nextRefreshDelay)) {
        return;
    }

    const timeoutMs = Math.max(250, Math.ceil(nextRefreshDelay) + 50);
    utcTimestampRefreshTimeoutId = setTimeout(() => {
        refreshUtcTimestamps(document);
    }, timeoutMs);
}

function refreshUtcTimestamps(root = document) {
    const targets = getUtcTimestampTargets(root);
    targets.forEach((el) => {
        if (el.dataset.timelineTime !== undefined) {
            const converted = formatTimelineTimestamp(el.dataset.utc, el.dataset.previousUtc);
            el.hidden = converted === '';
            el.textContent = converted;
            return;
        }
        const converted = formatCompactMessageTimestamp(el.dataset.utc, {
            dateOnly: el.dataset.dateOnly !== undefined,
        });
        if (converted) {
            el.textContent = converted;
        }
    });

    scheduleUtcTimestampRefresh();
}

window.refreshUtcTimestamps = refreshUtcTimestamps;

document.addEventListener('DOMContentLoaded', function () {
    refreshUtcTimestamps(document);
});

function formatFileSize(bytes) {
    const value = Number(bytes || 0);
    if (!Number.isFinite(value) || value <= 0) return uiText('file_size_kb', { size: 0 });

    const useMegabytes = value >= 1024 * 1024;
    const decimals = useMegabytes ? 2 : 1;
    const size = new Intl.NumberFormat(uiLanguage(), {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    }).format(value / (useMegabytes ? 1024 * 1024 : 1024));
    return uiText(useMegabytes ? 'file_size_mb' : 'file_size_kb', { size });
}

function getAttachmentCategory(ext) {
    const extension = String(ext).toLowerCase();
    if (['png', 'jpg', 'jpeg', 'webp'].includes(extension)) return 'image';
    return ['mp4', 'webm', 'mkv'].includes(extension) ? 'video' : 'file';
}

function normalizeAttachment(attachment) {
    if (!attachment || typeof attachment !== 'object') return null;

    const id = Number(attachment.id || 0);
    if (!Number.isFinite(id) || id <= 0) return null;

    return {
        id,
        original_name: String(attachment.original_name || uiText('attachment_label')),
        file_name: String(attachment.file_name || ''),
        file_extension: String(attachment.file_extension || ''),
        mime_type: String(attachment.mime_type || ''),
        file_size: Number(attachment.file_size || 0),
        width: Number(attachment.width || 0),
        height: Number(attachment.height || 0),
        url: String(attachment.url || ''),
        expires_at: String(attachment.expires_at || ''),
        expiry_seconds: Number(attachment.expiry_seconds || 0),
        is_deleted: Boolean(attachment.is_deleted),
        delete_reason: String(attachment.delete_reason || '')
    };
}

function formatAttachmentExpiryLabel(expirySeconds) {
    const seconds = Number(expirySeconds || 0);
    if (seconds === 2592000) return uiText('attachment_expiry_one_month');
    if (seconds === 86400) return uiText('attachment_expiry_one_day');
    if (seconds > 0 && seconds % 86400 === 0) return uiText('attachment_expiry_days', { count: seconds / 86400 });
    if (seconds > 0) return uiText('attachment_expiry_hours', { count: Math.ceil(seconds / 3600) });
    return uiText('attachment_no_expiry');
}

function renderMessageAttachments(attachments, canDelete = false, collapseImages = false) {
    if (!Array.isArray(attachments) || attachments.length === 0) {
        return '';
    }

    const cards = attachments
        .map(normalizeAttachment)
        .filter(Boolean)
        .map((attachment) => {
            if (attachment.is_deleted) {
                const reason = attachment.delete_reason === 'expired' ? uiText('attachment_expired') : uiText('attachment_deleted');
                return `
                    <div class="w-44 bg-zinc-800/70 border border-zinc-700 rounded-xl p-2">
                        <div class="w-full h-24 rounded-lg border border-zinc-700 bg-zinc-900/70 flex flex-col items-center justify-center gap-1.5">
                            <i class="fa-solid fa-file-circle-xmark text-2xl text-zinc-500"></i>
                            <span class="text-xs text-zinc-400 text-center px-2">${escapeHtml(reason)}</span>
                        </div>
                        <div class="mt-2 text-xs text-zinc-500 truncate" title="${escapeHtml(attachment.original_name)}">${escapeHtml(attachment.original_name)}</div>
                    </div>
                `;
            }

            const category = getAttachmentCategory(attachment.file_extension);
            const downloadAttr = escapeHtml(attachment.original_name || `${attachment.file_name}.${attachment.file_extension}`);
            const deleteButton = canDelete
                ? `<button type="button" class="text-red-300 hover:text-red-200 js-attachment-delete" data-attachment-id="${attachment.id}" title="${escapeHtml(uiText('delete_attachment'))}" aria-label="${escapeHtml(uiText('delete_attachment'))}"><i class="fa-solid fa-trash"></i></button>`
                : '';

            if (category === 'image' || category === 'video') {
                const imageLabel = collapseImages
                    ? `<span class="chat-image-filename"><i class="fa-regular fa-image" aria-hidden="true"></i>${escapeHtml(attachment.original_name)}</span>`
                    : `<img src="${escapeHtml(attachment.url)}" alt="${escapeHtml(attachment.original_name)}" class="w-full h-24 object-cover rounded-lg border border-zinc-700" loading="lazy" decoding="async">`;
                const preview = category === 'video'
                    ? `<video controls playsinline preload="none" src="${escapeHtml(attachment.url)}" aria-label="${escapeHtml(attachment.original_name)}"></video>`
                    : `<button type="button" class="js-lightbox-trigger block w-full" data-image-url="${escapeHtml(attachment.url)}" data-image-title="${escapeHtml(attachment.original_name)}">
                            ${imageLabel}
                        </button>`;
                const cardClass = category === 'video'
                    ? 'message-video-attachment bg-zinc-800/70 border border-zinc-700 rounded p-2'
                    : 'w-44 bg-zinc-800/70 border border-zinc-700 rounded-xl p-2';
                const widthToggle = category === 'video'
                    ? `<button type="button" class="message-video-width-toggle rounded border border-zinc-600 px-2 py-1 hover:bg-zinc-700" data-app-action="toggle-attachment-video-width" aria-pressed="false">
                            ${escapeHtml(uiText('attachment_video_wide_view'))}
                        </button>`
                    : '';
                return `
                    <div class="${cardClass}">
                        ${preview}
                        <div class="mt-2 text-xs text-zinc-400 flex items-center justify-between gap-2">
                            <span>${escapeHtml(formatFileSize(attachment.file_size))}</span>
                            <div class="flex items-center gap-2">
                                ${widthToggle}
                                ${deleteButton}
                                <a href="${escapeHtml(attachment.url)}" download="${downloadAttr}" class="text-zinc-300 hover:text-zinc-100" title="${escapeHtml(uiText('download'))}">
                                    <i class="fa-solid fa-download"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                `;
            }

            return `
                <div class="w-44 bg-zinc-800/70 border border-zinc-700 rounded-xl p-2">
                    <a href="${escapeHtml(attachment.url)}" download="${downloadAttr}" class="block w-full">
                        <div class="w-full h-24 rounded-lg border border-zinc-700 bg-zinc-800 flex flex-col items-center justify-center gap-1.5">
                            <i class="fa-solid fa-file text-2xl text-zinc-400"></i>
                            <span class="text-xs font-semibold text-zinc-300 uppercase">.${escapeHtml(attachment.file_extension)}</span>
                        </div>
                    </a>
                    <div class="mt-2 text-xs text-zinc-400 flex items-center justify-between gap-2">
                        <span class="truncate" title="${escapeHtml(attachment.original_name)}">${escapeHtml(attachment.original_name)}</span>
                        <div class="flex items-center gap-2 shrink-0">
                            ${deleteButton}
                            <a href="${escapeHtml(attachment.url)}" download="${downloadAttr}" class="text-zinc-300 hover:text-zinc-100" title="${escapeHtml(uiText('download'))}">
                                <i class="fa-solid fa-download"></i>
                            </a>
                        </div>
                    </div>
                </div>
            `;
        });

    if (!cards.length) return '';
    return `<div class="mt-3 flex flex-wrap gap-3">${cards.join('')}</div>`;
}

function avatarColorClasses(stableValue) {
    const palette = [
        'bg-emerald-700 text-emerald-100',
        'bg-blue-700 text-blue-100',
        'bg-violet-700 text-violet-100',
        'bg-amber-700 text-amber-100',
        'bg-cyan-700 text-cyan-100',
        'bg-fuchsia-700 text-fuchsia-100',
        'bg-rose-700 text-rose-100',
        'bg-indigo-700 text-indigo-100'
    ];

    const source = String(stableValue ?? '');
    if (!source) return palette[0];

    const hash = crc32(source);
    const index = hash % palette.length;
    return palette[index];
}

let crc32Table = null;

function getCrc32Table() {
    if (crc32Table) return crc32Table;

    crc32Table = new Uint32Array(256);
    for (let i = 0; i < 256; i += 1) {
        let c = i;
        for (let j = 0; j < 8; j += 1) {
            c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
        }
        crc32Table[i] = c >>> 0;
    }

    return crc32Table;
}

function crc32(value) {
    const table = getCrc32Table();
    const bytes = new TextEncoder().encode(String(value));
    let crc = 0 ^ (-1);

    for (let i = 0; i < bytes.length; i += 1) {
        crc = (crc >>> 8) ^ table[(crc ^ bytes[i]) & 0xFF];
    }

    return (crc ^ (-1)) >>> 0;
}

function avatarInitial(username) {
    const value = String(username ?? '').trim();
    if (!value) return '?';
    return value.charAt(0).toUpperCase();
}

function renderAvatarMarkup(user, sizeClasses = 'w-10 h-10', textSizeClass = 'text-sm') {
    const avatarUrl = String(user?.avatar_url || '').trim();
    const username = String(user?.username || '');

    if (avatarUrl) {
        return `<img src="${escapeHtml(avatarUrl)}" alt="${escapeHtml(username)} avatar" class="${sizeClasses} rounded-full object-cover border border-zinc-700">`;
    }

    const stableValue = String(user?.user_number || user?.id || user?.user_id || '');
    return `<div class="${sizeClasses} rounded-full border border-zinc-700 flex items-center justify-center font-semibold ${textSizeClass} ${avatarColorClasses(stableValue)}">${escapeHtml(avatarInitial(username))}</div>`;
}

function maybePromptForNewGroupName() {
    if (!currentChat) return;
    if (normalizeChatType(currentChat.type) !== 'group') return;

    const ownerUserId = Number(currentChat.owner_user_id || 0);
    const me = Number(currentUserId || 0);
    if (ownerUserId <= 0 || ownerUserId !== me) {
        return;
    }

    const params = new URLSearchParams(window.location.search);
    if (params.get('prompt_group_name') !== '1') {
        return;
    }

    params.delete('prompt_group_name');
    const nextQuery = params.toString();
    const nextUrl = `${window.location.pathname}${nextQuery ? `?${nextQuery}` : ''}${window.location.hash || ''}`;
    window.history.replaceState({}, '', nextUrl);

    if (typeof window.openRenameChatModal === 'function') {
        window.openRenameChatModal({ preferGroupNumber: true });
    }
}

function init() {
    bindGlobalCallBarInteractions();

    const chatView = document.getElementById('chat-view');
    if (chatView) {
        currentUserId = Number(chatView.dataset.currentUserId || 0);
        currentChat = {
            id: Number(chatView.dataset.chatId),
            viewing_history: !!chatView.querySelector('[data-chat-history]'),
            chat_number: chatView.dataset.chatNumber,
            type: normalizeChatType(chatView.dataset.chatType),
            owner_user_id: Number(chatView.dataset.chatOwnerId || 0),
            personal_user_id: Number(chatView.dataset.personalUserId || 0),
            can_send_messages: String(chatView.dataset.canSendMessages || '1') === '1',
            message_restriction_reason: String(chatView.dataset.messageRestrictionReason || ''),
            can_start_calls: String(chatView.dataset.canStartCalls || '1') === '1',
            user_in_active_call: String(chatView.dataset.userInActiveCall || '0') === '1',
            is_admin: String(chatView.dataset.isAdmin || '0') === '1',
            is_group_member: String(chatView.dataset.isGroupMember || '1') === '1',
            is_group_moderator: String(chatView.dataset.isGroupModerator || '0') === '1',
            group_visibility: String(chatView.dataset.groupVisibility || 'none'),
            group_edit_window: String(chatView.dataset.groupEditWindow || 'never'),
            group_delete_window: String(chatView.dataset.groupDeleteWindow || 'never')
        };

        // Extract usernames for call overlay labels
        localUsername = String(chatView.dataset.currentUsername || '');
        peerUsername = String(chatView.dataset.peerUsername || '');
        const localLabel = document.getElementById('local-username-label');
        if (localLabel) localLabel.textContent = localUsername || uiText('you');
        updateRemoteUsernameLabel();

        pendingAttachments = Array.isArray(window.PENDING_ATTACHMENTS)
            ? window.PENDING_ATTACHMENTS.map(normalizeAttachment).filter(Boolean)
            : [];
        applyEmojiRenderingToExistingMessages();
        applyInitialChatScrollPosition();
        bindEmojiDrawer();
        bindAttachmentsDrawer();
        bindAttachmentLightbox();
        bindAddUserModal();
        bindRenameChatModal();
        bindLeaveGroupModal();
        bindDeleteGroupModal();
        bindTakeOwnershipModal();
        bindMessageSettingsModal();
        bindGroupJoinRequestButtons();
        bindChannelDialogs(chatView);
        bindGroupMemberActionMenus();
        bindDeleteMessageModal();
        bindMessageEditAndDelete();
        bindChatHeaderMenu();
        bindConversationNotifications(chatView);
        bindMessageQuotesAndReactions();
        maybePromptForNewGroupName();
        setChatComposerEnabled(currentChat.can_send_messages !== false, currentChat.message_restriction_reason || '');
        setChatUserInActiveCall(currentChat.user_in_active_call === true);
        setChatCallEnabled(currentChat.can_start_calls !== false);
        refreshChatCallStatusBar({ force: true });
        if (typeof window.maybeJoinGroupCallFromPokeIntent === 'function') {
            window.maybeJoinGroupCallFromPokeIntent().catch(() => {});
        }
        startChatPolling();
        clearCurrentChatMessageNotifications().catch(() => {});
    }

    const messageForm = document.getElementById('message-form');
    if (messageForm) {
        messageForm.addEventListener('submit', (event) => {
            event.preventDefault();
            void submitChatMessage(messageForm);
        });
    }

    const messageInput = document.getElementById('message-input');
    if (messageInput) {
        bindComposerDraft(messageInput, currentChat, currentUserId);
        messageInput.addEventListener('input', handleMessageInputTyping);
        messageInput.addEventListener('blur', () => {
            if (!typingActive) return;
            typingActive = false;
            clearTypingStopTimer();
            sendTypingStatus(false).catch(() => {});
        });

        const flushTypingStatusBeacon = () => {
            if (!typingActive || !currentChat) return;
            typingActive = false;
            clearTypingStopTimer();

            const payload = new URLSearchParams({
                csrf_token: getCsrfToken(),
                chat_id: String(currentChat.id),
                is_typing: '0'
            });

            navigator.sendBeacon(appPath('/api/chats/typing'), payload);
        };

        if (!typingBeforeUnloadBound) {
            typingBeforeUnloadBound = true;
            window.addEventListener('beforeunload', flushTypingStatusBeacon);
            document.addEventListener('prologue:route-before', flushTypingStatusBeacon);
        }
    }

    const searchForm = document.getElementById('user-search-form');
    if (searchForm) {
        searchForm.addEventListener('submit', searchUsers);
    }

    const messageSearchForm = document.getElementById('message-search-form');
    if (messageSearchForm) {
        messageSearchForm.addEventListener('submit', searchMessages);
        const query = document.getElementById('message-search-input')?.value.trim() || '';
        const savedOnly = messageSearchForm.dataset.savedOnly === '1';
        if (savedOnly || query) searchMessagesPage(query, 1, savedOnly);
    }

    const postSearchForm = document.getElementById('post-search-form');
    if (postSearchForm) {
        postSearchForm.addEventListener('submit', searchPosts);
    }

    const urlParams = new URLSearchParams(window.location.search);
    const targetPostId = Number(urlParams.get('post') || 0);
    if (targetPostId > 0) {
        const targetPost = document.querySelector(`[data-profile-post-id="${targetPostId}"]`);
        if (targetPost) {
            setTimeout(() => {
                targetPost.scrollIntoView({ behavior: 'smooth', block: 'center' });
                targetPost.style.transition = 'box-shadow 1.5s ease';
                targetPost.style.boxShadow = '0 0 0 2px rgba(52,211,153,0.4)';
                setTimeout(() => { targetPost.style.boxShadow = ''; }, 2500);
            }, 100);
        }
    }

    bindInviteCopyButtons();
    bindInviteReferralModal();
    bindUnfriendModal();
    bindNewPostModal();
    bindProfilePostDeleteModal();
    bindProfilePosts();
    bindDashboardPostNavigation();
    bindAdminUsersPage();
    bindReportModal();
    bindPageToast();
    bindTrashDeleteModal();
    bindTimezoneCombobox();
    bindTimezoneSuggestionModal();
    bindStatusMenu();
    bindPresenceActivity();
    bindNotificationSettingsToggles();
    bindNotificationSoundPreviewButtons();
    bindBrowserPermissionChecks();
}

function initAppShell() {
    if (Number(currentUserId || 0) > 0) {
        initGlobalCallPersistence().catch(() => {});
        initCallLeaveBeacon();
    }
    if (document.getElementById('notification-history-button')) {
        if (window.BROWSER_NOTIFICATIONS_ENABLED && typeof Notification !== 'undefined' && Notification.permission === 'default') {
            Notification.requestPermission();
        }

        if (typeof window.initWebPushNotifications === 'function') {
            window.initWebPushNotifications().catch(() => {});
        }
        if (!serverConnectionOutage) fetchNotifications().catch(() => {});
    }

    if (!serverConnectionOutage) {
        loadSidebarChats().catch(() => {});
    }
    startShellPolling();
}

function bindTrashDeleteModal() {
    const modal = document.getElementById('trash-delete-modal');
    const form = document.getElementById('trash-delete-form');
    const cancel = document.getElementById('trash-delete-cancel');
    const submit = document.getElementById('trash-delete-submit');
    const chatIdInput = document.getElementById('trash-delete-chat-id');
    const description = document.getElementById('trash-delete-modal-description');
    const triggerButtons = Array.from(document.querySelectorAll('.js-trash-delete-open'));

    if (!modal || !form || !cancel || !submit || !chatIdInput || !description || triggerButtons.length === 0) return;

    const defaultDescription = uiText('delete_chat_confirm');

    const setOpenState = (isOpen) => {
        modal.classList.toggle('hidden', !isOpen);

        if (!isOpen) {
            submit.disabled = false;
            submit.textContent = uiText('delete_permanently');
            return;
        }

        submit.disabled = false;
        submit.textContent = uiText('delete_permanently');
        const focusableElements = modal.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
        if (focusableElements.length > 0) focusableElements[0].focus();
    };

    const closeModal = () => {
        setOpenState(false);
    };

    triggerButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const chatId = String(button.getAttribute('data-chat-id') || '').trim();
            const chatTitle = String(button.getAttribute('data-chat-title') || '').trim();

            if (!chatId) return;

            chatIdInput.value = chatId;
            description.textContent = chatTitle
                ? uiText('delete_named_chat_confirm', { name: chatTitle })
                : defaultDescription;

            setOpenState(true);
        });
    });

    cancel.addEventListener('click', (event) => {
        event.preventDefault();
        closeModal();
    });

    modal.addEventListener('click', (event) => {
        if (event.target !== modal) return;
        closeModal();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            if (modal.classList.contains('hidden')) return;
            closeModal();
        } else if (event.key === 'Tab') {
            if (modal.classList.contains('hidden')) return;
            const focusableElements = modal.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
            const first = focusableElements[0];
            const last = focusableElements[focusableElements.length - 1];
            if (event.shiftKey) {
                if (document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                }
            } else {
                if (document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        }
    });

    form.addEventListener('submit', () => {
        submit.disabled = true;
        submit.textContent = uiText('deleting');
    });
}

function bindTimezoneCombobox() {
    const root = document.querySelector('[data-timezone-combobox]');
    if (!root || root.dataset.bound === '1') return;

    const searchInput = document.getElementById('timezone-search-input');
    const hiddenInput = document.getElementById('timezone-hidden-input');
    const selectedLabel = document.getElementById('timezone-selected-label');
    const listbox = document.getElementById('timezone-options');
    const emptyState = root.querySelector('[data-timezone-empty]');
    const options = Array.from(root.querySelectorAll('[data-timezone-option]'));
    if (!searchInput || !hiddenInput || !selectedLabel || !listbox || options.length === 0) return;
    root.dataset.bound = '1';

    const normalize = (value) => String(value || '').toLowerCase().trim();
    let activeOptionId = '';

    const setAriaExpanded = (isExpanded) => {
        searchInput.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
    };

    const getVisibleOptions = () => options.filter((option) => !option.classList.contains('hidden'));

    const setActiveOption = (option) => {
        const visibleOptions = getVisibleOptions();
        visibleOptions.forEach((visibleOption) => {
            visibleOption.classList.remove('ring-1', 'ring-emerald-500/70');
        });

        if (!option) {
            activeOptionId = '';
            searchInput.removeAttribute('aria-activedescendant');
            return;
        }

        option.classList.add('ring-1', 'ring-emerald-500/70');
        activeOptionId = option.id;
        searchInput.setAttribute('aria-activedescendant', activeOptionId);
        option.scrollIntoView({ block: 'nearest' });
    };

    const updateSelectedOptionStyles = (selectedOffset) => {
        options.forEach((option) => {
            const optionOffset = String(option.getAttribute('data-timezone-offset') || '');
            const isSelected = optionOffset === selectedOffset;
            option.setAttribute('aria-selected', isSelected ? 'true' : 'false');

            option.classList.toggle('border-emerald-500', isSelected);
            option.classList.toggle('bg-emerald-500/15', isSelected);
            option.classList.toggle('text-emerald-200', isSelected);

            option.classList.toggle('border-transparent', !isSelected);
            option.classList.toggle('bg-zinc-800', !isSelected);
            option.classList.toggle('text-zinc-200', !isSelected);
        });
    };

    const applySelection = (option) => {
        if (!option) return;

        const offset = String(option.getAttribute('data-timezone-offset') || '').trim();
        const label = String(option.getAttribute('data-timezone-label') || '').trim();
        if (!offset || !label) return;

        hiddenInput.value = offset;
        selectedLabel.textContent = uiText('timezone_selected', { timezone: label });
        updateSelectedOptionStyles(offset);
    };

    const saveSelection = (option) => {
        const previous = hiddenInput.value;
        applySelection(option);
        if (hiddenInput.value !== previous) {
            hiddenInput.form?.dispatchEvent(new Event('causette:settings-change'));
        }
    };

    const filterOptions = () => {
        const query = normalize(searchInput.value);
        let visibleCount = 0;

        options.forEach((option) => {
            const label = normalize(option.getAttribute('data-timezone-label'));
            const searchTerms = normalize(option.getAttribute('data-timezone-search'));
            const shouldShow = query === '' || label.includes(query) || searchTerms.includes(query);
            option.classList.toggle('hidden', !shouldShow);
            if (shouldShow) {
                visibleCount += 1;
            }
        });

        if (emptyState) {
            emptyState.classList.toggle('hidden', visibleCount > 0);
        }

        if (visibleCount > 0) {
            setAriaExpanded(true);
            setActiveOption(getVisibleOptions()[0] || null);
        } else {
            setAriaExpanded(false);
            setActiveOption(null);
        }
    };

    const optionForOffset = (offset) => options.find((option) => option.getAttribute('data-timezone-offset') === offset);
    const currentOffset = String(hiddenInput.value || window.USER_TIMEZONE || 'UTC+0');
    applySelection(optionForOffset(currentOffset) || options[0]);
    searchInput.value = '';
    filterOptions();

    root.addEventListener('causette:timezone-saved', (event) => {
        applySelection(optionForOffset(event.detail));
    });

    searchInput.addEventListener('focus', () => {
        setAriaExpanded(getVisibleOptions().length > 0);
    });

    searchInput.addEventListener('input', () => {
        filterOptions();
    });

    searchInput.addEventListener('keydown', (event) => {
        const visibleOptions = getVisibleOptions();
        if (visibleOptions.length === 0) return;

        const activeIndex = visibleOptions.findIndex((option) => option.id === activeOptionId);

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            const nextIndex = activeIndex < 0 ? 0 : Math.min(visibleOptions.length - 1, activeIndex + 1);
            setActiveOption(visibleOptions[nextIndex]);
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            const previousIndex = activeIndex <= 0 ? 0 : activeIndex - 1;
            setActiveOption(visibleOptions[previousIndex]);
            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            const optionToSelect = activeIndex >= 0 ? visibleOptions[activeIndex] : visibleOptions[0];
            saveSelection(optionToSelect);
            searchInput.value = '';
            filterOptions();
            setAriaExpanded(false);
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            applySelection(optionForOffset(hiddenInput.value || 'UTC+0'));
            searchInput.value = '';
            filterOptions();
            setAriaExpanded(false);
        }
    });

    options.forEach((option) => {
        option.addEventListener('click', () => {
            saveSelection(option);
            searchInput.value = '';
            filterOptions();
            setAriaExpanded(false);
            searchInput.focus();
        });
    });
}

function formatUtcOffsetAsTimezoneLabel(utcOffsetMinutes) {
    if (!Number.isFinite(utcOffsetMinutes)) return null;

    const sign = utcOffsetMinutes >= 0 ? '+' : '-';
    const absoluteMinutes = Math.abs(Math.trunc(utcOffsetMinutes));
    const hours = Math.floor(absoluteMinutes / 60);
    const minutes = absoluteMinutes % 60;

    if (hours > 14 || (hours === 14 && minutes > 0)) {
        return null;
    }

    if (absoluteMinutes === 0) {
        return 'UTC+0';
    }

    if (minutes === 0) {
        return `UTC${sign}${hours}:00`;
    }

    return `UTC${sign}${hours}:${String(minutes).padStart(2, '0')}`;
}

function detectBrowserTimezoneLabel() {
    const now = new Date();
    const timezoneOffsetMinutes = now.getTimezoneOffset();
    if (!Number.isFinite(timezoneOffsetMinutes)) return null;
    return formatUtcOffsetAsTimezoneLabel(-timezoneOffsetMinutes);
}

function bindTimezoneSuggestionModal() {
    const userId = Number(window.CURRENT_USER_ID || 0);
    if (userId <= 0) return;

    const configuredTimezone = String(window.USER_TIMEZONE || 'UTC+0').trim();
    if (configuredTimezone !== 'UTC+0') return;

    const modal = document.getElementById('timezone-suggest-modal');
    const value = document.getElementById('timezone-suggest-value');
    const status = document.getElementById('timezone-suggest-status');
    const accept = document.getElementById('timezone-suggest-accept');
    const decline = document.getElementById('timezone-suggest-decline');
    if (!modal || !value || !status || !accept || !decline || modal.dataset.bound === '1') return;

    const guessedTimezone = detectBrowserTimezoneLabel();
    if (!guessedTimezone || guessedTimezone === 'UTC+0') return;

    const sessionKey = `${TIMEZONE_PROMPT_SESSION_KEY_PREFIX}${userId}`;
    try {
        if (window.sessionStorage.getItem(sessionKey) === '1') {
            return;
        }
        window.sessionStorage.setItem(sessionKey, '1');
    } catch {
    }

    modal.dataset.bound = '1';
    const previousFocus = document.activeElement;
    value.textContent = guessedTimezone;
    modal.classList.remove('hidden');
    modal.setAttribute('aria-hidden', 'false');
    decline.focus();

    const closeModal = () => {
        modal.classList.add('hidden');
        modal.setAttribute('aria-hidden', 'true');
        previousFocus?.focus();
    };

    decline.addEventListener('click', closeModal);

    accept.addEventListener('click', async () => {
        accept.disabled = true;
        decline.disabled = true;
        status.textContent = uiText('saving_time_zone');

        const result = await postForm('/settings/timezone', {
            csrf_token: getCsrfToken(),
            timezone: guessedTimezone
        }).catch(() => null);

        accept.disabled = false;
        decline.disabled = false;
        if (result?.success !== true || result.timezone !== guessedTimezone) {
            status.textContent = uiText('could_not_save_the_time_zone_please_try');
            return;
        }

        window.USER_TIMEZONE = result.timezone;
        document.querySelector('[data-timezone-combobox]')?.dispatchEvent(
            new CustomEvent('causette:timezone-saved', { detail: result.timezone })
        );
        closeModal();
        refreshUtcTimestamps();
        showToast(uiText('timezone_updated', { zone: result.timezone }), 'success');
    });

    modal.addEventListener('click', (event) => {
        if (event.target !== modal || accept.disabled) return;
        closeModal();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || accept.disabled) return;
        if (modal.classList.contains('hidden')) return;
        closeModal();
    });
}

function bindDashboardPostNavigation() {
    const postCards = Array.from(document.querySelectorAll('[data-dashboard-post-url]'));
    if (postCards.length === 0) return;

    const goToPost = (card) => {
        const url = String(card.getAttribute('data-dashboard-post-url') || '').trim();
        if (!url) return;
        if (typeof window.navigateApp === 'function') {
            window.navigateApp(url, { source: 'dashboard-card', updateHistory: true }).catch(() => {
                window.location.href = url;
            });
            return;
        }
        window.location.href = url;
    };

    postCards.forEach((card) => {
        card.addEventListener('click', (event) => {
            const interactiveTarget = event.target instanceof Element
                ? event.target.closest('a, button, input, textarea, select, [role="button"], [role="link"]')
                : null;
            if (interactiveTarget && interactiveTarget !== card) {
                return;
            }
            goToPost(card);
        });

        card.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            goToPost(card);
        });
    });
}

function bindAccountMenu() {
    const menu = document.getElementById('account-menu');
    if (!menu) return;

    const trigger = menu.querySelector('summary');
    const mobileSidebarToggle = document.getElementById('sidebar-toggle-mobile');
    const closeMenu = () => { menu.open = false; };

    document.addEventListener('click', (event) => {
        if (menu.open && !menu.contains(event.target)) closeMenu();
    });
    menu.addEventListener('click', (event) => {
        if (!(event.target instanceof Element) || !event.target.closest('a[href]')) return;
        closeMenu();
        const focusTarget = mobileSidebarToggle?.getClientRects().length ? mobileSidebarToggle : trigger;
        focusTarget.focus({ preventScroll: true });
    });
    menu.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !menu.open) return;
        event.preventDefault();
        closeMenu();
        trigger.focus();
    });
    registerRouteLifecycleHook('before', closeMenu);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) closeMenu();
    });
}

function syncMobileOverlayBackdrop() {
    const mobile = window.innerWidth < 1024;
    const backdrop = document.getElementById('mobile-overlay-backdrop');
    const sidebarOpen = mobile && document.getElementById('app-sidebar')?.classList.contains('mobile-open') === true;
    const notificationsOpen = mobile && document.getElementById('notification-history-panel')?.classList.contains('mobile-open') === true;
    document.getElementById('sidebar-toggle-mobile')?.setAttribute('aria-expanded', String(sidebarOpen));
    backdrop?.classList.toggle('visible', sidebarOpen || notificationsOpen);
}

function bindSidebarResize() {
    const sidebar = document.getElementById('app-sidebar');
    const handle = document.getElementById('sidebar-resize-handle');
    if (!sidebar || !handle) return;

    const storageKey = `causette.sidebar.width.${currentUserId}`;
    const desktop = window.matchMedia('(min-width: 1024px)');
    const width = () => Math.round(sidebar.getBoundingClientRect().width);
    const limits = () => {
        const style = window.getComputedStyle(sidebar);
        return ['--sidebar-min-width', '--sidebar-max-width'].map(name => parseInt(style.getPropertyValue(name), 10));
    };
    const updateAria = () => {
        if (!desktop.matches) return;
        const [min, max] = limits();
        handle.setAttribute('aria-valuemin', String(min));
        handle.setAttribute('aria-valuemax', String(max));
        handle.setAttribute('aria-valuenow', String(width()));
    };

    let ratio = 0;
    try {
        ratio = Number(window.localStorage.getItem(storageKey));
    } catch {}
    if (ratio > 0 && ratio <= 1) sidebar.style.setProperty('--sidebar-width', `${ratio * 100}vw`);

    const persistWidth = () => {
        try {
            if (ratio) window.localStorage.setItem(storageKey, String(ratio));
            else window.localStorage.removeItem(storageKey);
        } catch {}
    };
    const setWidth = (value, min, max) => {
        const bounded = Math.max(min, Math.min(max, value));
        ratio = bounded / window.innerWidth;
        sidebar.style.setProperty('--sidebar-width', `${ratio * 100}vw`);
        handle.setAttribute('aria-valuenow', String(Math.round(bounded)));
    };
    const resetWidth = () => {
        ratio = 0;
        sidebar.style.removeProperty('--sidebar-width');
        persistWidth();
        updateAria();
    };

    let drag = null;
    handle.addEventListener('pointerdown', (event) => {
        if (!desktop.matches || !event.isPrimary || event.button !== 0) return;
        event.preventDefault();
        const [min, max] = limits();
        drag = { id: event.pointerId, x: event.clientX, width: width(), min, max };
        handle.focus({ preventScroll: true });
        handle.setPointerCapture(event.pointerId);
        handle.dataset.resizing = 'true';
    });
    handle.addEventListener('pointermove', (event) => {
        if (event.pointerId !== drag?.id) return;
        setWidth(drag.width + event.clientX - drag.x, drag.min, drag.max);
    });
    handle.addEventListener('lostpointercapture', (event) => {
        if (event.pointerId !== drag?.id) return;
        drag = null;
        delete handle.dataset.resizing;
        persistWidth();
    });
    handle.addEventListener('dblclick', resetWidth);
    handle.addEventListener('keydown', (event) => {
        if (!desktop.matches) return;
        const [min, max] = limits();
        const target = { ArrowLeft: width() - 16, ArrowRight: width() + 16, Home: min, End: max };
        if (event.key === 'Enter') {
            event.preventDefault();
            resetWidth();
        } else if (Object.hasOwn(target, event.key)) {
            event.preventDefault();
            setWidth(target[event.key], min, max);
            persistWidth();
        }
    });
    window.addEventListener('resize', updateAria);
    updateAria();
}

function bindSidebarToggle() {
    const sidebar = document.getElementById('app-sidebar');
    const toggleBtn = document.getElementById('sidebar-toggle-mobile');
    const backdrop = document.getElementById('mobile-overlay-backdrop');
    if (!sidebar || !toggleBtn || !backdrop) return;
    if (toggleBtn.dataset.bound === '1') return;
    toggleBtn.dataset.bound = '1';

    const mobileLayout = window.matchMedia('(max-width: 1023px)');

    // Sync mobile top bar height to CSS variable for notification panel positioning
    const mobileTopBar = document.getElementById('mobile-top-bar');
    if (mobileTopBar) {
        const syncHeight = () => document.documentElement.style.setProperty('--mobile-top-bar-h', mobileTopBar.offsetHeight + 'px');
        syncHeight();
        window.addEventListener('resize', syncHeight);
    }

    const setSidebarOpen = (open, restoreFocus = false) => {
        const wasOpen = sidebar.classList.contains('mobile-open');
        sidebar.classList.toggle('mobile-open', open);
        syncMobileOverlayBackdrop();
        if (open && !wasOpen) sidebar.focus({ preventScroll: true });
        if (!open && wasOpen && restoreFocus) toggleBtn.focus({ preventScroll: true });
    };

    toggleBtn.addEventListener('click', () => {
        if (!mobileLayout.matches) return;
        const isOpen = sidebar.classList.contains('mobile-open');
        window.collapseNotificationPanel?.();
        setSidebarOpen(!isOpen, true);
    });

    document.getElementById('sidebar-close-mobile')?.addEventListener('click', () => setSidebarOpen(false, true));

    backdrop.addEventListener('click', () => {
        setSidebarOpen(false, true);
        window.collapseNotificationPanel?.(true);
    });

    sidebar.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || !sidebar.classList.contains('mobile-open')) return;
        event.preventDefault();
        setSidebarOpen(false, true);
    });
    mobileLayout.addEventListener('change', () => {
        if (!mobileLayout.matches) setSidebarOpen(false);
    });

    // Auto-close sidebar on mobile when a navigation link or chat item is clicked
    sidebar.addEventListener('click', (event) => {
        if (!mobileLayout.matches) return;
        if (!sidebar.classList.contains('mobile-open')) return;
        const action = event.target instanceof Element
            ? event.target.closest('a[href], [data-chat-id], [data-app-action="create-group-chat"]')
            : null;
        if (action) {
            setSidebarOpen(false, true);
        }
    });
}

window.sendFriendRequest = sendFriendRequest;
window.sendFriendRequestByValue = sendFriendRequestByValue;
window.acceptFriendRequest = acceptFriendRequest;
window.cancelFriendRequest = cancelFriendRequest;
window.openUnfriendModal = openUnfriendModal;
window.toggleFavoriteUser = toggleFavoriteUser;
window.searchUsers = searchUsers;
window.searchMessages = searchMessages;
window.searchPosts = searchPosts;
window.toggleAdminUserMenu = toggleAdminUserMenu;
window.changeAdminUserGroup = changeAdminUserGroup;
window.confirmAdminUserRoleAction = confirmAdminUserRoleAction;
window.banAdminUser = banAdminUser;
window.confirmAdminUserBanAction = confirmAdminUserBanAction;
window.deleteAdminUser = deleteAdminUser;
window.createGroupChat = createGroupChat;
window.addGroupMemberByUsername = addGroupMemberByUsername;
window.removeGroupMember = removeGroupMember;
window.leaveCurrentGroup = leaveCurrentGroup;
window.deleteCurrentGroup = deleteCurrentGroup;
window.openNewPostModal = openNewPostModal;
window.reportTarget = reportTarget;
window.startVoiceCall = startVoiceCall;
window.acceptCall = acceptCall;
window.declineCall = declineCall;
window.toggleMute = toggleMute;
window.toggleVideoInCall = toggleVideoInCall;
window.toggleScreenShare = toggleScreenShare;
window.startScreenShare = startScreenShare;
window.closeScreenShareModal = closeScreenShareModal;
window.endCall = endCall;

let appInitStarted = false;

function bindDynamicViewportHeight() {
    if (document.documentElement.dataset.appVhBound === '1') return;
    document.documentElement.dataset.appVhBound = '1';

    const syncViewportHeight = () => {
        const viewportHeight = window.visualViewport?.height || window.innerHeight;
        if (!Number.isFinite(viewportHeight) || viewportHeight <= 0) return;
        document.documentElement.style.setProperty('--app-vh', `${Math.round(viewportHeight)}px`);
    };

    syncViewportHeight();
    window.addEventListener('resize', syncViewportHeight);
    window.visualViewport?.addEventListener('resize', syncViewportHeight);
    window.visualViewport?.addEventListener('scroll', syncViewportHeight);
}

function bindAppActions() {
    const actions = new Map(Object.entries({
        'start-voice-call': () => startVoiceCall(),
        'join-call': () => joinCall(),
        'accept-call': () => acceptCall(),
        'decline-call': () => declineCall(),
        'end-call': () => endCall(),
        'decline-incoming-call': () => declineIncomingCallWaiting(),
        'switch-incoming-call': () => switchToIncomingCallWaiting(),
        'toggle-call-participants': () => toggleCallParticipantsPanel(),
        'toggle-call-self-view': () => toggleCallSelfView(),
        'open-call-settings': () => openCallSettingsModal(),
        'close-call-settings': () => closeCallSettingsModal(),
        'set-call-overlay': (data) => setCallOverlayMode(data.mode),
        'toggle-pip': () => togglePipMode(),
        'toggle-mute': () => toggleMute(),
        'toggle-video': () => toggleVideoInCall(),
        'toggle-attachment-video-width': (_data, button) => {
            button.setAttribute('aria-pressed', String(button.getAttribute('aria-pressed') !== 'true'));
        },
        'toggle-screen-share': () => toggleScreenShare(),
        'start-screen-share': (data) => startScreenShare(
            data.quality, Boolean(document.getElementById('remember-screenshare-quality')?.checked)
        ),
        'close-screen-share': () => closeScreenShareModal(),
        'clear-notifications': () => clearAllNotifications(),
        'new-post': () => openNewPostModal(),
        'create-group-chat': () => createGroupChat(),
        'toggle-saved-message': (_data, button) => toggleSavedMessage(button),
        'open-add-user': () => window.openAddUserModal?.(),
        'approve-group-join': (data) => approveGroupJoinRequest(Number(data.userId)),
        'deny-group-join': (data) => denyGroupJoinRequest(Number(data.userId)),
        'poke-group-member': (data) => pokeGroupMember(Number(data.userId), data.username),
        'demote-group-moderator': (data) => demoteGroupModerator(Number(data.userId), data.username),
        'promote-group-moderator': (data) => promoteGroupModerator(Number(data.userId), data.username),
        'unmute-group-member': (data) => unmuteGroupMember(Number(data.userId), data.username),
        'mute-group-member': (data) => muteGroupMember(Number(data.userId), data.username),
        'remove-group-member': (data) => removeGroupMember(Number(data.userId), data.username),
        'toggle-favorite-user': (data) => toggleFavoriteUser(Number(data.userId), data.favorite === '1' ? 1 : 0),
        'unfriend': (data) => openUnfriendModal(Number(data.userId)),
        'accept-friend-request': (data) => acceptFriendRequest(Number(data.userId)),
        'cancel-friend-request': (data) => cancelFriendRequest(Number(data.userId)),
        'send-friend-request': (data) => sendFriendRequestByValue(data.userNumber),
        'report-user': (data) => reportTarget('user', Number(data.userId)),
        'toggle-admin-user-menu': (data) => toggleAdminUserMenu(Number(data.userId)),
        'confirm-admin-user-role': (data) => confirmAdminUserRoleAction(Number(data.userId)),
        'confirm-admin-user-ban': (data) => confirmAdminUserBanAction(Number(data.userId)),
        'delete-admin-user': (data) => deleteAdminUser(Number(data.userId)),
        'manage-api-key': (data) => window.manageKey?.(Number(data.keyId), data.keyName, data.keyChats, data.keyIps, data.keyType),
        'expire-api-key': (data) => window.expireKey?.(Number(data.keyId), data.keyName),
        'copy-api-key': () => window.copyNewKey?.(),
        'reload-page': () => location.reload(),
        'copy-recovery-codes': async (data, button) => {
            const codes = Array.from(document.querySelectorAll('#recovery-codes-grid span'), (entry) => entry.textContent);
            await navigator.clipboard.writeText(codes.join('\n'));
            button.textContent = data.copiedLabel;
            setTimeout(() => { button.textContent = data.copyLabel; }, 2000);
        },
    }));
    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element && event.target.closest('button[data-app-action]');
        if (!button || button.disabled) return;
        actions.get(button.dataset.appAction)?.(button.dataset, button);
    });
    document.addEventListener('submit', (event) => {
        const message = event.target.dataset?.confirmMessage;
        if (message && !window.confirm(message)) {
            event.preventDefault();
        }
    });
}

function startAppInitOnce() {
    if (appInitStarted) return;
    appInitStarted = true;
    bindConversationSwitcher();
    bindThreadDialog();
    bindComposerDraftLifecycle();
    bindDynamicViewportHeight();
    applyTopProgressPreference();
    bindServerConnectionOverlayControls();
    bindServerConnectionEvents();
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
        beginServerConnectionRecovery();
    }
    currentClientRenderedUrl = window.location.pathname + window.location.search + window.location.hash;
    bindClientNavigation();
    bindAppActions();
    bindNotificationHistory();
    bindSidebarToggle();
    bindSidebarResize();
    bindAccountMenu();
    init();
    initAppShell();
}

window.navigateApp = navigateApp;
window.reloadAppView = reloadAppView;
window.registerRouteLifecycleHook = registerRouteLifecycleHook;

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startAppInitOnce, { once: true });
} else {
    startAppInitOnce();
}
