// Extracted from app.js for feature-focused organization.

const PENDING_PAGE_TOAST_STORAGE_KEY = 'pending_page_toast';
const NOTIFICATION_RAIL_HIDE_DELAY_MS = 2000;
let notificationHistoryHasEntries = false;
let notificationRailHideTimer = null;
let notificationHistoryOpenedEmpty = false;
let applyNotificationHistoryLayout = () => {};
let notificationRefresh = null;
const notificationReadsInFlight = new Set();

function queuePendingPageToast(message, kind = 'info') {
    const payload = {
        message: String(message || '').trim(),
        kind: String(kind || 'info').trim() || 'info'
    };

    if (!payload.message) return;

    try {
        sessionStorage.setItem(PENDING_PAGE_TOAST_STORAGE_KEY, JSON.stringify(payload));
    } catch {
        // Best effort only.
    }
}

function consumePendingPageToast() {
    try {
        const raw = sessionStorage.getItem(PENDING_PAGE_TOAST_STORAGE_KEY);
        if (!raw) return null;

        sessionStorage.removeItem(PENDING_PAGE_TOAST_STORAGE_KEY);

        const parsed = JSON.parse(raw);
        const message = String(parsed?.message || '').trim();
        if (!message) return null;

        return {
            message,
            kind: String(parsed?.kind || 'info').trim() || 'info'
        };
    } catch {
        return null;
    }
}

function normalizeNotificationIds(ids) {
    if (!Array.isArray(ids)) return [];

    const unique = new Set();
    for (const value of ids) {
        const id = Number(value);
        if (Number.isFinite(id) && id > 0) {
            unique.add(id);
        }
    }

    return Array.from(unique);
}

async function markNotificationsSeen(ids) {
    const normalizedIds = normalizeNotificationIds(ids);
    if (normalizedIds.length === 0) return;

    await postForm('/api/notifications/seen', {
        csrf_token: getCsrfToken(),
        ids: normalizedIds.join(',')
    });
}


function isNotificationHistoryExpanded() {
    return Boolean(window.NOTIFICATION_SIDEBAR_EXPANDED)
        && (notificationHistoryHasEntries || notificationRailHideTimer !== null || notificationHistoryOpenedEmpty);
}

function syncNotificationHistoryRail(hasEntries) {
    if (hasEntries === notificationHistoryHasEntries) return;

    notificationHistoryHasEntries = hasEntries;
    notificationHistoryOpenedEmpty = false;
    if (hasEntries) {
        if (notificationRailHideTimer !== null) clearTimeout(notificationRailHideTimer);
        notificationRailHideTimer = null;
    } else {
        notificationRailHideTimer = setTimeout(() => {
            notificationRailHideTimer = null;
            applyNotificationHistoryLayout();
        }, NOTIFICATION_RAIL_HIDE_DELAY_MS);
    }
    applyNotificationHistoryLayout();
}

function syncToastHostPosition() {
    const host = document.getElementById('toast-host');
    if (!host) return;

    if (isNotificationHistoryExpanded() && window.innerWidth >= 1024) {
        host.style.right = 'calc(min(95vw, 24rem) + 1.25rem)';
        return;
    }

    host.style.right = '1.25rem';
}

function clearActiveToastPopup(toastId) {
    const activeToast = activeToastPopups.get(toastId);
    if (!activeToast) return;

    if (activeToast.timeoutId) {
        clearTimeout(activeToast.timeoutId);
    }
    if (activeToast.element) {
        activeToast.element.remove();
    }
    activeToastPopups.delete(toastId);
}

function scheduleToastExpirySweep() {
    if (toastExpirySweepTimeoutId) {
        clearTimeout(toastExpirySweepTimeoutId);
        toastExpirySweepTimeoutId = null;
    }

    const now = Date.now();
    let nextExpiryAt = 0;

    for (const toast of toastHistory) {
        const expiresAt = Number(toast?.expiresAt || 0);
        if (!Number.isFinite(expiresAt) || expiresAt <= 0) continue;
        if (expiresAt <= now) {
            nextExpiryAt = now;
            break;
        }
        if (nextExpiryAt === 0 || expiresAt < nextExpiryAt) {
            nextExpiryAt = expiresAt;
        }
    }

    if (nextExpiryAt === 0) return;

    toastExpirySweepTimeoutId = setTimeout(() => {
        pruneExpiredToasts();
    }, Math.max(0, nextExpiryAt - now));
}

function pruneExpiredToasts() {
    const now = Date.now();
    const activeToasts = [];
    const expiredToastIds = [];

    for (const toast of toastHistory) {
        const expiresAt = Number(toast?.expiresAt || 0);
        if (Number.isFinite(expiresAt) && expiresAt > 0 && expiresAt <= now) {
            expiredToastIds.push(toast.id);
            continue;
        }
        activeToasts.push(toast);
    }

    if (expiredToastIds.length > 0) {
        toastHistory = activeToasts;
        expiredToastIds.forEach((toastId) => clearActiveToastPopup(toastId));
        renderToastHistory();
    }

    scheduleToastExpirySweep();
}

function dismissVisibleNotificationToasts() {
    const idsToDismiss = [];
    for (const [toastId, activeToast] of activeToastPopups.entries()) {
        if (activeToast?.metadata?.notificationId) {
            idsToDismiss.push(toastId);
        }
    }

    idsToDismiss.forEach((toastId) => clearActiveToastPopup(toastId));
}

function renderTextWithOpenMojiMarkup(value) {
    const text = String(value ?? '');

    if (typeof renderPlainTextWithEmoji === 'function') {
        try {
            return renderPlainTextWithEmoji(text);
        } catch {
            // Fallback below.
        }
    }

    return escapeHtml(text).replace(/\n/g, '<br>');
}

function appendTextWithOpenMojiNodes(container, value) {
    if (!container) return;

    const source = String(value ?? '');
    const supportsGraphemeSegmentation = typeof getGraphemeClusters === 'function';
    const supportsOpenMojiLookup = typeof findOpenMojiForGrapheme === 'function';

    const appendPlainTextSegment = (segment) => {
        if (!segment) return;

        const graphemes = supportsGraphemeSegmentation
            ? getGraphemeClusters(String(segment ?? ''))
            : Array.from(String(segment ?? ''));

        for (const grapheme of graphemes) {
            if (grapheme === '\n') {
                container.appendChild(document.createElement('br'));
                continue;
            }

            if (supportsOpenMojiLookup) {
                const emojiMatch = findOpenMojiForGrapheme(grapheme);
                if (emojiMatch?.url) {
                    const img = document.createElement('img');
                    img.src = String(emojiMatch.url);
                    img.alt = grapheme;
                    img.className = 'inline-block w-7 h-7 align-[-0.2em] mx-[1px]';
                    img.loading = 'lazy';
                    img.decoding = 'async';
                    container.appendChild(img);
                    continue;
                }
            }

            container.appendChild(document.createTextNode(grapheme));
        }
    };

    const linkPattern = /(https?:\/\/[^\s<]+|\/c\/\d{4}-\d{4}-\d{4}-\d{4}\/delete)/gi;
    let cursor = 0;
    let match = linkPattern.exec(source);

    while (match) {
        const tokenStart = match.index;
        if (tokenStart > cursor) {
            appendPlainTextSegment(source.slice(cursor, tokenStart));
        }

        const matchedUrl = String(match[0] || '');
        const deleteChatPattern = /^\/c\/\d{4}-\d{4}-\d{4}-\d{4}\/delete$/i;
        const anchor = document.createElement('a');
        anchor.href = matchedUrl;

        if (deleteChatPattern.test(matchedUrl)) {
            anchor.className = 'text-red-400 hover:text-red-300 hover:underline underline-offset-2';
            anchor.textContent = uiText('delete_chat');
        } else {
            anchor.className = 'causette-accent hover:text-emerald-300 hover:underline underline-offset-2';
            anchor.target = '_blank';
            anchor.rel = 'noopener noreferrer';
            anchor.textContent = matchedUrl;
        }

        container.appendChild(anchor);
        cursor = linkPattern.lastIndex;
        match = linkPattern.exec(source);
    }

    if (cursor < source.length) {
        appendPlainTextSegment(source.slice(cursor));
    }
}

function showToast(message, kind = 'info', metadata = null) {
    const host = document.getElementById('toast-host');
    if (!host) return;

    syncToastHostPosition();

    const toastId = toastHistoryNextId++;
    const excludeFromHistory = Boolean(metadata?.excludeFromHistory);
    const explicitPersistent = metadata?.persistent === true;
    const explicitTemporary = metadata?.temporary === true;
    const hasNotificationId = Boolean(metadata?.notificationId);
    const defaultDurationMs = 4000;
    const providedDurationMs = Number(metadata?.durationMs);
    const durationMs = Number.isFinite(providedDurationMs) && providedDurationMs > 0
        ? Math.trunc(providedDurationMs)
        : defaultDurationMs;
    const isTemporary = explicitTemporary || (!explicitPersistent && !hasNotificationId);
    const createdAt = Date.now();
    const expiresAt = isTemporary ? (createdAt + durationMs) : null;

    if (!excludeFromHistory) {
        toastHistory.unshift({
            id: toastId,
            message,
            kind,
            createdAt,
            isTemporary,
            expiresAt,
            metadata
        });
        if (toastHistory.length > MAX_TOAST_HISTORY) {
            toastHistory = toastHistory.slice(0, MAX_TOAST_HISTORY);
        }
        renderToastHistory();
        scheduleToastExpirySweep();
    }

    const isNotificationToast = Boolean(metadata?.notificationId);
    if (isNotificationToast && isNotificationHistoryExpanded()) {
        return;
    }

    const el = document.createElement('div');
    const color = kind === 'error' ? 'border-red-700 text-red-200 bg-red-950/80' : kind === 'success' ? 'border-emerald-700 text-emerald-100 bg-emerald-950/80' : 'border-zinc-700 text-zinc-100 bg-zinc-900/95';
    el.className = `border ${color} px-4 py-3 rounded-xl shadow-xl`;
    appendTextWithOpenMojiNodes(el, message);
    host.appendChild(el);

    const timeoutId = setTimeout(() => {
        clearActiveToastPopup(toastId);
    }, durationMs);

    activeToastPopups.set(toastId, {
        element: el,
        timeoutId,
        metadata
    });
}

function formatCountBadgeValue(value) {
    const safe = Math.max(0, Number(value || 0));
    if (!Number.isFinite(safe)) return '0';
    return safe > 99 ? '99+' : String(Math.trunc(safe));
}

function getBaseDocumentTitle() {
    if (baseDocumentTitle) return baseDocumentTitle;

    const currentTitle = String(document.title || '').trim();
    baseDocumentTitle = currentTitle.replace(/^\(\d+\+?\)\s*/, '').trim() || 'Causette';
    return baseDocumentTitle;
}

function updateNotificationCountInTitle(count) {
    const safeCount = Math.max(0, Number(count || 0));
    const titleBase = getBaseDocumentTitle();

    if (!Number.isFinite(safeCount) || safeCount <= 0) {
        document.title = titleBase;
        return;
    }

    document.title = `(${formatCountBadgeValue(safeCount)}) ${titleBase}`;
}

function setCountBadgeState(badge, count) {
    if (!badge) return;

    const safeCount = Math.max(0, Number(count || 0));
    if (!Number.isFinite(safeCount) || safeCount <= 0) {
        badge.textContent = '0';
        badge.classList.add('hidden');
        return;
    }

    badge.textContent = formatCountBadgeValue(safeCount);
    badge.classList.remove('hidden');
}

function updateFriendRequestBadges(count) {
    setCountBadgeState(document.getElementById('sidebar-friends-request-badge'), count);
    setCountBadgeState(document.getElementById('friends-requests-tab-badge'), count);
}

function updateMobileNotificationBadge() {
    const mobileBadge = document.getElementById('notification-history-count-mobile');
    setCountBadgeState(mobileBadge, Math.max(unreadNotificationCount, toastHistory.length));
}

let webPushStatusCache = null;

function base64UrlToUint8Array(base64UrlValue) {
    const value = String(base64UrlValue || '').trim();
    if (!value) return null;

    const padded = value + '='.repeat((4 - (value.length % 4)) % 4);
    const normalized = padded.replaceAll('-', '+').replaceAll('_', '/');
    const decoded = atob(normalized);
    const bytes = new Uint8Array(decoded.length);
    for (let i = 0; i < decoded.length; i += 1) {
        bytes[i] = decoded.charCodeAt(i);
    }
    return bytes;
}

async function fetchWebPushStatus(forceRefresh = false) {
    if (!forceRefresh && webPushStatusCache) {
        return webPushStatusCache;
    }

    const response = await fetch(appPath('/api/push/status'), {
        method: 'GET',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        },
        cache: 'no-store'
    });

    const data = await response.json();
    if (!response.ok || !data?.success) {
        throw new Error(data?.error || uiText('push_status_unavailable'));
    }

    if (data.csrf_token) {
        window.CSRF_TOKEN = data.csrf_token;
    }

    webPushStatusCache = data;
    return data;
}

async function getServiceWorkerRegistration() {
    if (!('serviceWorker' in navigator)) {
        throw new Error(uiText('push_service_worker_unsupported'));
    }

    const registration = await navigator.serviceWorker.register(appPath('/service-worker.js'), { scope: appPath('/') });
    if (registration.active?.state === 'activated') return registration;

    const worker = registration.installing || registration.waiting || registration.active;
    const activationError = () => new Error(uiText('push_service_worker_not_ready'));
    if (!worker) throw activationError();

    // The global ready promise can resolve to an older worker at a broader scope.
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => finish(activationError()), 10000);
        function finish(error) {
            clearTimeout(timer);
            worker.removeEventListener('statechange', onStateChange);
            if (error) reject(error);
            else resolve(registration);
        }
        function onStateChange() {
            if (registration.active?.state === 'activated') finish();
            else if (worker.state === 'redundant') finish(activationError());
        }
        worker.addEventListener('statechange', onStateChange);
        onStateChange();
    });
}

async function syncPushSubscriptionWithServer(subscription) {
    if (!subscription) {
        throw new Error(uiText('push_subscription_missing'));
    }

    const subscriptionJson = subscription.toJSON ? subscription.toJSON() : null;
    const endpoint = String(subscription?.endpoint || subscriptionJson?.endpoint || '').trim();
    const p256dh = String(subscriptionJson?.keys?.p256dh || '').trim();
    const auth = String(subscriptionJson?.keys?.auth || '').trim();

    if (!endpoint || !p256dh || !auth) {
        throw new Error(uiText('push_subscription_invalid'));
    }

    const result = await postForm('/api/push/subscribe', {
        csrf_token: getCsrfToken(),
        endpoint,
        p256dh,
        auth
    });

    if (result?.success !== true || typeof result.csrf_token !== 'string' || !result.csrf_token) {
        throw new Error(result?.error || uiText('push_subscription_save_failed'));
    }

    window.CSRF_TOKEN = result.csrf_token;
}

async function unsubscribePushSubscriptionOnServer(subscription) {
    const endpoint = String(subscription?.endpoint || '').trim();
    if (!endpoint) {
        return;
    }

    try {
        const result = await postForm('/api/push/unsubscribe', {
            csrf_token: getCsrfToken(),
            endpoint
        });
        if (result?.csrf_token) {
            window.CSRF_TOKEN = result.csrf_token;
        }
    } catch {
        // Best effort only.
    }
}

async function enableWebPushNotifications() {
    const status = await fetchWebPushStatus();
    if (!status?.configured || !status?.vapid_public_key) {
        throw new Error(uiText('push_not_configured'));
    }

    if (!('PushManager' in window)) {
        throw new Error(uiText('push_not_supported'));
    }

    if (typeof Notification === 'undefined') {
        throw new Error(uiText('browser_notifications_unavailable'));
    }

    if (Notification.permission === 'default') {
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            throw new Error(uiText('push_permission_required'));
        }
    }

    if (Notification.permission !== 'granted') {
        throw new Error(uiText('push_permission_blocked'));
    }

    const registration = await getServiceWorkerRegistration();
    const existingSubscription = await registration.pushManager.getSubscription();
    let subscription = existingSubscription;

    if (!subscription) {
        const applicationServerKey = base64UrlToUint8Array(status.vapid_public_key);
        if (!applicationServerKey) {
            throw new Error(uiText('push_vapid_key_invalid'));
        }

        try {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey
            });
        } catch (error) {
            if (error?.name === 'NotAllowedError') {
                throw new Error(uiText('push_permission_blocked'));
            }
            throw new Error(uiText('push_subscription_create_failed'));
        }
    }

    await syncPushSubscriptionWithServer(subscription);
    window.WEB_PUSH_NOTIFICATIONS_ENABLED = true;
}

async function disableWebPushNotifications() {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
        window.WEB_PUSH_NOTIFICATIONS_ENABLED = false;
        return;
    }

    const registration = await getServiceWorkerRegistration();
    const subscription = await registration.pushManager.getSubscription();
    if (!subscription) {
        window.WEB_PUSH_NOTIFICATIONS_ENABLED = false;
        return;
    }

    await unsubscribePushSubscriptionOnServer(subscription);
    await subscription.unsubscribe().catch(() => {});
    window.WEB_PUSH_NOTIFICATIONS_ENABLED = false;
}

async function initWebPushNotifications() {
    try {
        const status = await fetchWebPushStatus(true);
        if (!status?.configured) {
            return;
        }

        if (!window.WEB_PUSH_NOTIFICATIONS_ENABLED) {
            return;
        }

        await enableWebPushNotifications();
    } catch {
        // Keep polling fallback active if push setup fails.
    }
}


function applyNotificationSettingState(setting, enabled) {
    const isEnabled = Boolean(enabled);
    if (setting === 'browser_notifications') {
        window.BROWSER_NOTIFICATIONS_ENABLED = isEnabled;
        return;
    }
    if (setting === 'web_push_notifications') {
        window.WEB_PUSH_NOTIFICATIONS_ENABLED = isEnabled;
        return;
    }
    if (setting === 'sound_poke' || setting === 'sound_friend_request') {
        window.NOTIFICATION_SOUND_POKE_ENABLED = isEnabled;
        return;
    }
    if (setting === 'sound_new_message') {
        window.NOTIFICATION_SOUND_NEW_MESSAGE_ENABLED = isEnabled;
        return;
    }
    if (setting === 'sound_other_notifications') {
        window.NOTIFICATION_SOUND_OTHER_ENABLED = isEnabled;
        return;
    }
    if (setting === 'sound_outgoing_call_ring') {
        window.NOTIFICATION_SOUND_OUTGOING_CALL_RING_ENABLED = isEnabled;
    }
}

function setNotificationSettingsStatus(text, kind = 'info') {
    const statusEl = document.getElementById('notification-settings-status');
    if (!statusEl) return;

    const kindClassMap = {
        info: 'text-zinc-500',
        success: 'text-emerald-400',
        error: 'text-red-400'
    };

    statusEl.classList.remove('text-zinc-500', 'text-emerald-400', 'text-red-400');
    statusEl.classList.add(kindClassMap[kind] || kindClassMap.info);
    statusEl.textContent = text;
}

function bindNotificationSettingsToggles() {
    const toggleNodes = Array.from(document.querySelectorAll('[data-notification-setting]'));
    if (toggleNodes.length === 0) return;

    toggleNodes.forEach((toggleNode) => {
        toggleNode.addEventListener('change', async () => {
            const setting = String(toggleNode.dataset.notificationSetting || '').trim();
            if (!setting) return;

            const enabled = Boolean(toggleNode.checked);
            const previousEnabled = !enabled;

            toggleNode.disabled = true;
            setNotificationSettingsStatus(uiText('notification_settings_saving'), 'info');

            try {
                if (setting === 'web_push_notifications' && enabled) {
                    // The subscription endpoint persists the preference after registering this browser.
                    await enableWebPushNotifications();
                } else {
                    const result = await postForm('/settings/notifications', {
                        csrf_token: getCsrfToken(),
                        setting,
                        enabled: enabled ? '1' : '0'
                    });
                    if (!result.success) {
                        throw new Error(result.error || uiText('unable_to_save_notification_setting'));
                    }
                    if (setting === 'web_push_notifications') await disableWebPushNotifications().catch(() => {});
                }

                applyNotificationSettingState(setting, enabled);
                if (setting === 'browser_notifications' && enabled && typeof Notification !== 'undefined' && Notification.permission === 'default') {
                    Notification.requestPermission();
                }
                setNotificationSettingsStatus(uiText('notification_settings_saved'), 'success');
            } catch (error) {
                toggleNode.checked = previousEnabled;
                applyNotificationSettingState(setting, previousEnabled);

                const message = setting === 'web_push_notifications' && error.message
                    ? error.message : uiText('notification_settings_save_failed');
                setNotificationSettingsStatus(message, 'error');
                showToast(message, 'error');
            } finally {
                toggleNode.disabled = false;
            }
        });
    });
}

function getNotificationSoundBucket(notificationOrType) {
    const normalizedType = String(notificationOrType?.type || notificationOrType || '').trim().toLowerCase();
    if (normalizedType === 'poke') return 'poke';
    if (normalizedType === 'message') return 'new_message';

    // Stored call notifications are refusals. Incoming calls ring through call.js.
    return 'other';
}

function isNotificationSoundEnabled(bucket) {
    if (bucket === 'new_message') {
        return Boolean(window.NOTIFICATION_SOUND_NEW_MESSAGE_ENABLED);
    }
    if (bucket === 'poke') {
        return Boolean(window.NOTIFICATION_SOUND_POKE_ENABLED);
    }
    if (bucket === 'call') {
        return Boolean(window.NOTIFICATION_SOUND_OTHER_ENABLED);
    }
    return Boolean(window.NOTIFICATION_SOUND_OTHER_ENABLED);
}

function shouldSuppressNotificationSoundPlayback() {
    if (typeof shouldSuppressNotificationSoundsDuringCall !== 'function') {
        return false;
    }

    try {
        return Boolean(shouldSuppressNotificationSoundsDuringCall());
    } catch {
        return false;
    }
}

function shouldSuppressBrowserNotificationPlayback() {
    if (typeof shouldSuppressNotificationSoundsDuringCall !== 'function') {
        return false;
    }

    try {
        return Boolean(shouldSuppressNotificationSoundsDuringCall());
    } catch {
        return false;
    }
}

function stopAllNotificationSounds() {
    notificationSoundAudioByBucket.forEach((audio) => {
        if (!audio) return;
        audio.pause();
        audio.currentTime = 0;
    });
}

function playNotificationSoundBucket(bucket) {
    if (shouldSuppressNotificationSoundPlayback()) {
        stopAllNotificationSounds();
        return;
    }

    if (
        bucket === 'call'
        && typeof callRingingAudio !== 'undefined'
        && callRingingAudio
        && !callRingingAudio.paused
    ) {
        return;
    }

    const soundFile = NOTIFICATION_SOUND_FILE_BY_BUCKET[bucket] || NOTIFICATION_SOUND_FILE_BY_BUCKET.other;
    if (!soundFile) return;

    let audio = notificationSoundAudioByBucket.get(bucket);
    if (!audio) {
        audio = new Audio(soundFile);
        audio.preload = 'auto';
        notificationSoundAudioByBucket.set(bucket, audio);
    }

    audio.currentTime = 0;
    audio.play().catch(() => {});
}

function playNotificationSoundForType(notificationOrType) {
    const bucket = getNotificationSoundBucket(notificationOrType);
    if (!isNotificationSoundEnabled(bucket)) return;
    playNotificationSoundBucket(bucket);
}

function bindNotificationSoundPreviewButtons() {
    const previewButtons = Array.from(document.querySelectorAll('[data-notification-sound-preview]'));
    if (previewButtons.length === 0) return;

    let activeButton = null;
    let activeAudio = null;

    function stopActive() {
        if (activeAudio) {
            activeAudio.pause();
            activeAudio.currentTime = 0;
        }
        if (activeButton) {
            activeButton.textContent = uiText('preview');
        }
        activeButton = null;
        activeAudio = null;
    }

    previewButtons.forEach((previewButton) => {
        previewButton.addEventListener('click', () => {
            if (shouldSuppressNotificationSoundPlayback()) {
                stopActive();
                return;
            }

            const bucket = String(previewButton.dataset.notificationSoundPreview || '').trim();
            if (!bucket) return;

            if (activeButton === previewButton) {
                stopActive();
                return;
            }

            stopActive();

            const soundFile = NOTIFICATION_SOUND_FILE_BY_BUCKET[bucket] || NOTIFICATION_SOUND_FILE_BY_BUCKET.other;
            if (!soundFile) return;

            let audio = notificationSoundAudioByBucket.get(bucket);
            if (!audio) {
                audio = new Audio(soundFile);
                audio.preload = 'auto';
                notificationSoundAudioByBucket.set(bucket, audio);
            }

            audio.currentTime = 0;
            audio.play().catch(() => {});

            activeButton = previewButton;
            activeAudio = audio;
            previewButton.textContent = uiText('pause');

            audio.addEventListener('ended', function onEnded() {
                audio.removeEventListener('ended', onEnded);
                if (activeButton === previewButton) {
                    stopActive();
                }
            });
        });
    });
}

function setBrowserPermissionStatus(type, label, kind = 'info') {
    const statusNode = document.querySelector(`[data-browser-permission-status="${type}"]`);
    if (!statusNode) return;

    statusNode.textContent = label;
    statusNode.classList.remove(
        'border-zinc-600',
        'bg-zinc-700/50',
        'text-zinc-200',
        'border-emerald-500/40',
        'bg-emerald-700/30',
        'text-emerald-100',
        'border-amber-500/40',
        'bg-amber-700/30',
        'text-amber-100',
        'border-red-500/40',
        'bg-red-700/30',
        'text-red-100'
    );

    if (kind === 'granted') {
        statusNode.classList.add('border-emerald-500/40', 'bg-emerald-700/30', 'text-emerald-100');
        return;
    }

    if (kind === 'prompt') {
        statusNode.classList.add('border-amber-500/40', 'bg-amber-700/30', 'text-amber-100');
        return;
    }

    if (kind === 'denied') {
        statusNode.classList.add('border-red-500/40', 'bg-red-700/30', 'text-red-100');
        return;
    }

    statusNode.classList.add('border-zinc-600', 'bg-zinc-700/50', 'text-zinc-200');
}

function setBrowserPermissionTestButtonState(type, kind = 'info') {
    const buttonNode = document.querySelector(`[data-browser-permission-test="${type}"]`);
    if (!buttonNode) return;

    const shouldShow = kind === 'prompt' || kind === 'denied';
    buttonNode.classList.toggle('hidden', !shouldShow);
}

async function queryBrowserPermissionState(permissionName) {
    if (!navigator?.permissions || typeof navigator.permissions.query !== 'function') {
        return null;
    }

    try {
        const permissionStatus = await navigator.permissions.query({ name: permissionName });
        return String(permissionStatus?.state || '').trim().toLowerCase() || null;
    } catch {
        return null;
    }
}

async function getSoundPlaybackPermissionState() {
    const testSource = NOTIFICATION_SOUND_FILE_BY_BUCKET.other;
    if (!testSource) {
        return { kind: 'info', label: uiText('permission_unavailable') };
    }

    try {
        const audio = new Audio(testSource);
        audio.preload = 'none';
        audio.muted = true;
        audio.volume = 0;

        const playResult = audio.play();
        if (playResult && typeof playResult.then === 'function') {
            await playResult;
        }

        audio.pause();
        return { kind: 'granted', label: uiText('permission_allowed') };
    } catch (error) {
        const errorName = String(error?.name || '').trim();
        if (errorName === 'NotAllowedError') {
            return { kind: 'prompt', label: uiText('permission_needs_interaction') };
        }
        return { kind: 'info', label: uiText('permission_unknown') };
    }
}

function stopStreamTracks(stream) {
    if (!stream || typeof stream.getTracks !== 'function') return;

    const tracks = stream.getTracks();
    tracks.forEach((track) => {
        try {
            track.stop();
        } catch {
            // ignore
        }
    });
}

function mapPermissionStateToBadge(state) {
    if (state === 'granted') {
        return { kind: 'granted', label: uiText('permission_allowed') };
    }
    if (state === 'prompt') {
        return { kind: 'prompt', label: uiText('permission_ask_first') };
    }
    if (state === 'denied') {
        return { kind: 'denied', label: uiText('permission_blocked') };
    }
    return { kind: 'info', label: uiText('permission_unknown') };
}

async function updateBrowserPermissionsStatuses() {
    const sectionNode = document.getElementById('browser-permissions-list');
    if (!sectionNode) return;

    const soundState = await getSoundPlaybackPermissionState();
    setBrowserPermissionStatus('sound', soundState.label, soundState.kind);
    setBrowserPermissionTestButtonState('sound', soundState.kind);

    const hasMediaDevices = Boolean(navigator?.mediaDevices);
    const hasUserMedia = hasMediaDevices && typeof navigator.mediaDevices.getUserMedia === 'function';
    if (!hasUserMedia) {
        setBrowserPermissionStatus('camera', uiText('permission_unavailable'), 'info');
        setBrowserPermissionTestButtonState('camera', 'info');
        setBrowserPermissionStatus('microphone', uiText('permission_unavailable'), 'info');
        setBrowserPermissionTestButtonState('microphone', 'info');
    } else {
        const cameraState = await queryBrowserPermissionState('camera');
        const microphoneState = await queryBrowserPermissionState('microphone');
        const cameraBadge = mapPermissionStateToBadge(cameraState);
        const microphoneBadge = mapPermissionStateToBadge(microphoneState);
        setBrowserPermissionStatus('camera', cameraBadge.label, cameraBadge.kind);
        setBrowserPermissionTestButtonState('camera', cameraBadge.kind);
        setBrowserPermissionStatus('microphone', microphoneBadge.label, microphoneBadge.kind);
        setBrowserPermissionTestButtonState('microphone', microphoneBadge.kind);
    }

}

async function testBrowserPermission(type) {
    const permissionType = String(type || '').trim();
    if (!permissionType) return;

    if (permissionType === 'sound') {
        await getSoundPlaybackPermissionState();
        return;
    }

    if (!navigator?.mediaDevices) {
        throw new Error(uiText('permissions_media_unavailable'));
    }

    if (permissionType === 'camera') {
        if (typeof navigator.mediaDevices.getUserMedia !== 'function') {
            throw new Error(uiText('permissions_camera_unsupported'));
        }
        const stream = await navigator.mediaDevices.getUserMedia({ video: true });
        stopStreamTracks(stream);
        return;
    }

    if (permissionType === 'microphone') {
        if (typeof navigator.mediaDevices.getUserMedia !== 'function') {
            throw new Error(uiText('permissions_microphone_unsupported'));
        }
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        stopStreamTracks(stream);
        return;
    }

}

function bindBrowserPermissionChecks() {
    const sectionNode = document.getElementById('browser-permissions-list');
    if (!sectionNode) return;

    const testButtons = Array.from(document.querySelectorAll('[data-browser-permission-test]'));
    testButtons.forEach((buttonNode) => {
        buttonNode.addEventListener('click', async () => {
            const type = String(buttonNode.dataset.browserPermissionTest || '').trim();
            if (!type) return;

            const previousText = buttonNode.textContent;
            buttonNode.disabled = true;
            buttonNode.textContent = uiText('testing');

            try {
                await testBrowserPermission(type);
            } catch (error) {
                const errorName = String(error?.name || '').trim();
                const isDenied = errorName === 'NotAllowedError' || errorName === 'PermissionDeniedError';
                if (!isDenied) {
                    showToast(uiActionError(error.message, 'unable_to_test_permission'), 'error');
                }
            } finally {
                await updateBrowserPermissionsStatuses().catch(() => {});
                buttonNode.disabled = false;
                buttonNode.textContent = previousText || uiText('test_permission');
            }
        });
    });

    updateBrowserPermissionsStatuses().catch(() => {
        setBrowserPermissionStatus('sound', uiText('permission_unknown'), 'info');
        setBrowserPermissionTestButtonState('sound', 'info');
        setBrowserPermissionStatus('camera', uiText('permission_unknown'), 'info');
        setBrowserPermissionTestButtonState('camera', 'info');
        setBrowserPermissionStatus('microphone', uiText('permission_unknown'), 'info');
        setBrowserPermissionTestButtonState('microphone', 'info');
    });
}

function fetchNotifications() {
    notificationRefresh ??= refreshNotificationHistory().finally(() => { notificationRefresh = null; });
    return notificationRefresh;
}

async function refreshNotificationHistory() {
    const res = await fetch(appPath('/notifications'));
    const data = await res.json();
    if (data.csrf_token) {
        window.CSRF_TOKEN = data.csrf_token;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.setAttribute('content', data.csrf_token);
    }
    const notifications = data.notifications || [];
    const serverSeenIds = new Set(normalizeNotificationIds(data.seen_ids || []));
    unreadNotificationCount = notifications.reduce((total, notification) => {
        const notificationId = Number(notification.id);
        const isUnread = Number(notification.read) === 0;
        if (!Number.isFinite(notificationId) || notificationId <= 0) return total;
        if (!isUnread || serverSeenIds.has(notificationId)) return total;
        return total + 1;
    }, 0);
    updateNotificationCountInTitle(unreadNotificationCount);
    updateMobileNotificationBadge();
    const incomingFriendRequestCount = Number(data.incoming_friend_request_count);
    if (Number.isFinite(incomingFriendRequestCount) && incomingFriendRequestCount >= 0) {
        updateFriendRequestBadges(incomingFriendRequestCount);
    }
    seenNotificationIds = serverSeenIds;
    const newlySeenIds = [];

    // Track which notification IDs are already in toastHistory
    const existingNotificationIds = new Set();
    for (const toast of toastHistory) {
        const nid = Number(toast?.metadata?.notificationId || 0);
        if (nid > 0) existingNotificationIds.add(nid);
    }

    for (const notification of notifications) {
        const notificationId = Number(notification.id);
        if (!Number.isFinite(notificationId) || notificationId <= 0) continue;
        const noticeText = notification.message ? notification.title + ': ' + notification.message : notification.title;

        if (!seenNotificationIds.has(notificationId) && Number(notification.read) === 0) {
            seenNotificationIds.add(notificationId);
            newlySeenIds.push(notificationId);
            playNotificationSoundForType(notification);
            if (shouldSuppressNotificationToast(notification)) {
                continue;
            }
            showToast(noticeText, 'info', {
                notificationId,
                type: String(notification.type || ''),
                title: String(notification.title || ''),
                link: notification.link ? String(notification.link) : null,
                persistent: true
            });
            if (
                window.BROWSER_NOTIFICATIONS_ENABLED
                && !shouldSuppressBrowserNotificationPlayback()
                && typeof Notification !== 'undefined'
                && Notification.permission === 'granted'
            ) {
                new Notification(notification.title, { body: notification.message });
            }
        } else if (Number(notification.read) === 0 && !existingNotificationIds.has(notificationId)) {
            // Restore unread but already-seen notifications into toast history
            // so they persist across page reloads
            const toastId = toastHistoryNextId++;
            toastHistory.push({
                id: toastId,
                message: noticeText,
                kind: 'info',
                createdAt: notification.created_at || Date.now(),
                isTemporary: false,
                expiresAt: null,
                metadata: {
                    notificationId,
                    type: String(notification.type || ''),
                    title: String(notification.title || ''),
                    link: notification.link ? String(notification.link) : null,
                    persistent: true
                }
            });
            existingNotificationIds.add(notificationId);
        }
    }

    if (toastHistory.length > MAX_TOAST_HISTORY) {
        toastHistory = toastHistory.slice(0, MAX_TOAST_HISTORY);
    }
    renderToastHistory();

    if (newlySeenIds.length > 0) {
        await markNotificationsSeen(newlySeenIds);
    }
    await clearCurrentChatMessageNotifications();
}


function bindPageToast() {
    const toastData = document.getElementById('page-toast');
    const queuedToast = consumePendingPageToast();
    if (queuedToast) {
        showToast(queuedToast.message, queuedToast.kind, { temporary: true });
    }

    if (!toastData) return;

    const message = (toastData.dataset.toastMessage || '').trim();
    const kind = (toastData.dataset.toastKind || 'info').trim();
    if (!message) return;

    showToast(message, kind, { temporary: true });
}

function formatToastTime(timestamp) {
    if (typeof formatCompactMessageTimestamp === 'function') {
        return formatCompactMessageTimestamp(timestamp);
    }

    try {
        const parsed = new Date(timestamp);
        return isNaN(parsed.getTime()) ? '' : parsed.toLocaleString();
    } catch {
        return '';
    }
}

function getNotificationIconClass(toast) {
    const meta = toast?.metadata;
    const type = String(meta?.type || '').toLowerCase();
    const title = String(meta?.title || '').toLowerCase();

    if (type === 'message') return 'fa-solid fa-message';
    if (type === 'poke') return 'fa-solid fa-hand-point-right';
    if (type === 'call' || title === 'incoming call') return 'fa-solid fa-phone';
    if (type === 'friend_request' || title === 'friend request'
        || type === 'friend_request_accepted' || title === 'friend request accepted') return 'fa-solid fa-user-plus';
    if ((type === 'report' && title === 'update available') || title === 'update available') return 'fa-solid fa-arrow-up-from-bracket';

    return 'fa-solid fa-bell';
}

function renderNotificationIconPreview() {
    const preview = document.getElementById('notification-icon-preview');
    if (!preview) return;

    if (isNotificationHistoryExpanded() || window.innerWidth < 1024) {
        preview.classList.add('hidden');
        return;
    }

    const now = Date.now();
    const visibleToasts = toastHistory.filter(toast => {
        const expiresAt = Number(toast?.expiresAt || 0);
        return !(Number.isFinite(expiresAt) && expiresAt > 0 && expiresAt <= now);
    });

    if (visibleToasts.length === 0) {
        preview.classList.add('hidden');
        preview.innerHTML = '';
        return;
    }

    preview.classList.remove('hidden');
    preview.innerHTML = visibleToasts.map(toast => {
        const iconClass = getNotificationIconClass(toast);
        const color = toast.kind === 'error' ? 'text-red-300' : toast.kind === 'success' ? 'text-emerald-300' : 'text-zinc-400';
        return `<div class="flex items-center justify-center border-b border-zinc-800 notification-icon-row"><i class="${iconClass} ${color} text-base"></i></div>`;
    }).join('');
}

function renderToastHistory() {
    const list = document.getElementById('notification-history-list');
    const badge = document.getElementById('notification-history-count');
    const now = Date.now();
    const visibleToasts = [];
    const expiredToastIds = [];

    for (const toast of toastHistory) {
        const expiresAt = Number(toast?.expiresAt || 0);
        if (Number.isFinite(expiresAt) && expiresAt > 0 && expiresAt <= now) {
            expiredToastIds.push(toast.id);
            continue;
        }
        visibleToasts.push(toast);
    }

    if (expiredToastIds.length > 0) {
        toastHistory = visibleToasts;
        expiredToastIds.forEach((toastId) => clearActiveToastPopup(toastId));
    }

    syncNotificationHistoryRail(visibleToasts.length > 0);

    if (badge) {
        if (visibleToasts.length > 0) {
            badge.textContent = String(Math.min(visibleToasts.length, 99));
            badge.classList.remove('hidden');
        } else {
            badge.classList.add('hidden');
        }
    }

    updateMobileNotificationBadge();

    const clearBtn = document.getElementById('notification-clear-all-btn');
    if (clearBtn) {
        if (visibleToasts.length > 0 && isNotificationHistoryExpanded()) {
            clearBtn.classList.remove('hidden');
        } else {
            clearBtn.classList.add('hidden');
        }
    }

    if (!list) return;

    list.innerHTML = visibleToasts.map((toast, index) => {
        const color = toast.kind === 'error' ? 'text-red-300' : toast.kind === 'success' ? 'text-emerald-300' : 'text-zinc-300';
        const action = getNotificationAction(toast);
        const isClickable = Boolean(action?.href);
        const isTemporary = Boolean(toast.isTemporary);
        const expiresAt = Number(toast?.expiresAt || 0);
        const remainingMs = isTemporary && Number.isFinite(expiresAt)
            ? Math.max(0, expiresAt - now)
            : 0;
        const expiryBorder = isTemporary
            ? `<div class="absolute bottom-0 left-0 h-0.5 bg-zinc-500 origin-left" data-toast-expiry-ms="${remainingMs}"></div>`
            : '';
        const createdAt = String(toast.createdAt || '');
        return `
            <div class="relative px-4 py-3 border-b border-zinc-800 ${isClickable ? 'hover:bg-zinc-800 cursor-pointer' : ''}" data-toast-id="${toast.id}" ${isClickable ? `data-toast-link="${escapeHtml(action.href)}"` : ''}>
                <div class="text-sm ${color}" data-toast-message-index="${index}"></div>
                <div class="text-xs text-zinc-500 mt-1" data-utc="${escapeHtml(createdAt)}" title="${escapeHtml(createdAt)}">${escapeHtml(formatToastTime(createdAt))}</div>
                ${expiryBorder}
            </div>
        `;
    }).join('') || `<div class="px-4 py-3 text-zinc-400 text-sm">${escapeHtml(uiText('no_notifications_yet'))}</div>`;

    list.querySelectorAll('[data-toast-expiry-ms]').forEach((bar) => {
        bar.style.animationDuration = `${bar.dataset.toastExpiryMs}ms`;
    });

    const messageNodes = list.querySelectorAll('[data-toast-message-index]');
    messageNodes.forEach((node) => {
        const index = Number(node.getAttribute('data-toast-message-index'));
        if (!Number.isFinite(index) || index < 0 || index >= visibleToasts.length) return;

        appendTextWithOpenMojiNodes(node, visibleToasts[index].message);
        node.removeAttribute('data-toast-message-index');
    });

    if (typeof window.refreshUtcTimestamps === 'function') {
        window.refreshUtcTimestamps(list);
    }

    scheduleToastExpirySweep();
    renderNotificationIconPreview();
}

function getNotificationAction(toast) {
    const meta = toast?.metadata;
    if (!meta || !meta.link) return null;

    const type = String(meta.type || '').toLowerCase();
    const title = String(meta.title || '').toLowerCase();
    const link = String(meta.link).trim();
    if (!link.startsWith('/') || link.startsWith('//')) return null;
    const target = new URL(appPath(link), window.location.origin);
    if (target.origin !== window.location.origin || appRoute(target.pathname) === null) return null;
    const href = target.pathname + target.search + target.hash;

    if (['message', 'group_join_request', 'group_join_approved', 'group_join_denied'].includes(type)) {
        return { href };
    }

    if (type === 'call' || title === 'incoming call') {
        return { href };
    }

    if (type === 'poke' || title === 'call poke') {
        return { href: withPokeJoinIntent(href) };
    }

    if (type === 'friend_request' || title === 'friend request') {
        return { href };
    }

    if (type === 'friend_request_accepted' || title === 'friend request accepted') {
        return { href };
    }

    if (type === 'report' && title === 'update available') {
        return null;
    }

    if (type === 'report' || title === 'new report') {
        return { href };
    }

    return null;
}

function withPokeJoinIntent(linkValue) {
    const rawLink = String(linkValue || '').trim();
    if (!rawLink) return rawLink;

    try {
        const targetUrl = new URL(rawLink, window.location.origin);
        if (targetUrl.searchParams.get('join_call') !== '1') {
            targetUrl.searchParams.set('join_call', '1');
        }
        if (!targetUrl.searchParams.get('join_source')) {
            targetUrl.searchParams.set('join_source', 'poke');
        }
        return targetUrl.pathname + targetUrl.search + targetUrl.hash;
    } catch {
        return rawLink;
    }
}

async function handleToastHistoryClick(event) {
    const row = event.target.closest('[data-toast-id]');
    if (!row) return;

    const toastId = Number(row.dataset.toastId || 0);
    if (!toastId) return;

    const clickedToast = toastHistory.find(item => item.id === toastId);
    if (!clickedToast) return;

    const action = getNotificationAction(clickedToast);

    toastHistory = toastHistory.filter(item => item.id !== toastId);
    renderToastHistory();
    clearActiveToastPopup(toastId);

    if (clickedToast.metadata?.notificationId) {
        const result = await postForm('/api/notifications/read', {
            csrf_token: getCsrfToken(),
            id: String(clickedToast.metadata.notificationId)
        });
        if (result.success) {
            unreadNotificationCount = Math.max(0, unreadNotificationCount - 1);
            updateNotificationCountInTitle(unreadNotificationCount);
            updateMobileNotificationBadge();
        }
    }

    if (action?.href) {
        // Close notification panel before navigating
        if (typeof window.collapseNotificationPanel === 'function') {
            window.collapseNotificationPanel();
        }

        const targetUrl = new URL(action.href, window.location.origin);
        if (targetUrl.origin === window.location.origin && typeof window.navigateApp === 'function') {
            window.navigateApp(targetUrl.pathname + targetUrl.search + targetUrl.hash, {
                source: 'notification-click',
                updateHistory: true
            }).catch(() => {
                window.location.href = action.href;
            });
        } else {
            window.location.href = action.href;
        }
    }
}

function bindNotificationHistory() {
    const button = document.getElementById('notification-history-button');
    const desktopLauncher = document.getElementById('notification-history-launcher');
    const mobileButton = document.getElementById('notification-history-button-mobile');
    const panel = document.getElementById('notification-history-panel');
    const list = document.getElementById('notification-history-list');
    const title = document.getElementById('notification-history-title');
    const header = document.getElementById('notification-history-header');
    const clear = document.getElementById('notification-clear-all-btn');
    if (!button || !desktopLauncher || !mobileButton || !panel || !list || !title || !header || !clear) return;

    const mobileLayout = window.matchMedia('(max-width: 1023px)');
    const sidebar = document.getElementById('app-sidebar');
    let pendingSave = null;
    let saving = false;

    const focusHistoryControl = () => {
        const railHidden = panel.classList.contains('notification-history-empty');
        (mobileLayout.matches ? mobileButton : railHidden ? desktopLauncher : button).focus();
    };

    applyNotificationHistoryLayout = () => {
        const expanded = isNotificationHistoryExpanded();
        const mobileOpen = mobileLayout.matches && expanded;
        const railHidden = !expanded && !notificationHistoryHasEntries && notificationRailHideTimer === null;
        const visible = mobileLayout.matches ? mobileOpen : !railHidden;
        const hadFocus = !visible && panel.contains(document.activeElement);
        panel.classList.toggle('mobile-open', mobileOpen);
        panel.classList.toggle('notification-history-empty', railHidden);
        panel.inert = !visible;
        panel.classList.toggle('w-20', !expanded);
        panel.classList.toggle('w-96', expanded);
        panel.classList.toggle('max-w-[95vw]', expanded);
        list.classList.toggle('hidden', !expanded);
        title.classList.toggle('hidden', !expanded);
        clear.classList.toggle('hidden', !expanded || toastHistory.length === 0);
        header.classList.toggle('justify-center', !expanded);
        header.classList.toggle('justify-between', expanded);
        button.setAttribute('aria-expanded', String(expanded));
        desktopLauncher.setAttribute('aria-expanded', String(expanded));
        mobileButton.setAttribute('aria-expanded', String(expanded));

        if (mobileOpen) sidebar?.classList.remove('mobile-open');
        syncMobileOverlayBackdrop();
        syncToastHostPosition();
        renderNotificationIconPreview();
        if (hadFocus) focusHistoryControl();
    };

    const saveExpandedState = async (expanded) => {
        pendingSave = expanded;
        if (saving) return;
        saving = true;
        // Keep at most one write in flight so quick toggles persist in the right order.
        while (pendingSave !== null) {
            const value = pendingSave;
            pendingSave = null;
            await postForm('/api/notifications/sidebar-state', {
                csrf_token: getCsrfToken(),
                expanded: value ? '1' : '0'
            }).catch(() => {});
        }
        saving = false;
    };

    const setExpanded = (expanded, restoreFocus = false) => {
        if (expanded === isNotificationHistoryExpanded()) return;
        window.NOTIFICATION_SIDEBAR_EXPANDED = expanded;
        notificationHistoryOpenedEmpty = expanded && !notificationHistoryHasEntries;
        applyNotificationHistoryLayout();
        if (expanded) {
            dismissVisibleNotificationToasts();
            if (mobileLayout.matches) button.focus();
        } else if (restoreFocus) {
            focusHistoryControl();
        }
        saveExpandedState(expanded);
    };

    const toggle = () => setExpanded(!isNotificationHistoryExpanded(), true);
    button.addEventListener('click', toggle);
    desktopLauncher.addEventListener('click', toggle);
    mobileButton.addEventListener('click', toggle);
    list.addEventListener('click', handleToastHistoryClick);
    panel.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !isNotificationHistoryExpanded()) return;
        event.preventDefault();
        setExpanded(false, true);
    });
    window.collapseNotificationPanel = (restoreFocus = false) => setExpanded(false, restoreFocus);
    mobileLayout.addEventListener('change', applyNotificationHistoryLayout);

    applyNotificationHistoryLayout();
    renderToastHistory();
}

function shouldSuppressNotificationToast(notification) {
    return isToastForCurrentChatMessage({metadata: notification});
}

function getNormalizedChatNumberFromNotificationLink(linkValue) {
    const link = String(linkValue || '').trim();
    if (!link) return '';

    const match = link.match(/\/c\/([^/?#]+)/i);
    if (!match) return '';

    return String(match[1] || '').replace(/\D/g, '');
}

function isToastForCurrentChatMessage(toast) {
    if (!toast || !toast.metadata) return false;

    const metadata = toast.metadata;
    const type = String(metadata.type || '').toLowerCase();
    if (type !== 'message') return false;

    const currentChatNumber = String(currentChat?.chat_number || '').replace(/\D/g, '');
    if (!currentChatNumber) return false;

    const notificationChatNumber = getNormalizedChatNumberFromNotificationLink(metadata.link);
    if (notificationChatNumber === '' || notificationChatNumber !== currentChatNumber) return false;
    const threadId = String(metadata.link).match(/[?&]thread=(\d+)(?:[&#]|$)/)?.[1];
    if (!threadId) return !currentChat?.viewing_history;
    const dialog = document.getElementById('message-thread');
    return dialog?.open === true && dialog.dataset.loadedThreadId === threadId;
}

async function clearCurrentChatMessageNotifications() {
    const chat = currentChat;
    const chatView = document.getElementById('chat-view');
    if (!chat || chatView?.dataset.chatId !== String(chat.id)) return;

    const matchingToasts = toastHistory.filter((toast) => isToastForCurrentChatMessage(toast));
    if (matchingToasts.length === 0) return;

    let clearedCount = 0;

    for (const toast of matchingToasts) {
        if (currentChat !== chat || !chatView.isConnected) break;
        const notificationId = Number(toast?.metadata?.notificationId || 0);
        if (!Number.isFinite(notificationId) || notificationId <= 0 || notificationReadsInFlight.has(notificationId)) {
            continue;
        }

        notificationReadsInFlight.add(notificationId);
        try {
            const result = await postForm('/api/notifications/read', {
                csrf_token: getCsrfToken(),
                id: String(notificationId)
            });

            if (!result?.success) {
                continue;
            }
        } catch {
            continue;
        } finally {
            notificationReadsInFlight.delete(notificationId);
        }

        toastHistory = toastHistory.filter((item) => item.id !== toast.id);
        clearActiveToastPopup(toast.id);
        clearedCount += 1;
    }

    if (clearedCount > 0) {
        unreadNotificationCount = Math.max(0, unreadNotificationCount - clearedCount);
        updateNotificationCountInTitle(unreadNotificationCount);
        renderToastHistory();
    }
}


async function clearAllNotifications() {
    const btn = document.getElementById('notification-clear-all-btn');
    if (btn) btn.disabled = true;

    try {
        await postForm('/api/notifications/clear', {
            csrf_token: getCsrfToken()
        });
    } catch (e) {
        showToast(uiText('failed_to_clear_notifications'), 'error');
        if (btn) btn.disabled = false;
        return;
    }

    for (const toast of toastHistory) {
        clearActiveToastPopup(toast.id);
    }
    toastHistory = [];
    unreadNotificationCount = 0;
    updateNotificationCountInTitle(0);
    renderToastHistory();

    if (btn) btn.disabled = false;
}

window.initWebPushNotifications = initWebPushNotifications;
