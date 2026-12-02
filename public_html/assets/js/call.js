// Extracted from app.js for feature-focused organization.

// ── Speaking detection state ──────────────────────────────────────────────────
let speakingAudioCtx = null;
let localSpeakingRaf = null;
let localParticipantSpeaking = false;
const remoteAnalysers = new Map();
const CALL_SESSION_STORAGE_KEY = 'prologue.activeCallSession';
const CALL_OVERLAY_STORAGE_KEY = 'prologue.activeCallOverlayMode';
const CALL_PREFERRED_MIC_KEY = 'prologue.preferredMicDeviceId';
const CALL_NOISE_SUPPRESSION_KEY = 'causette.callNoiseSuppression';
let hideCallSelfView = false;
const CALL_PREFERRED_CAMERA_KEY = 'prologue.preferredCameraDeviceId';
let currentCameraQuality = null;
const CALL_MIC_VOLUME_KEY = 'prologue.micVolume';
const CALL_SPEAKER_VOLUME_KEY = 'prologue.speakerVolume';
const CALL_SELF_FOCUS_PEER_ID = -1;
let micGainNode = null;
let micGainSource = null;
let micGainDestination = null;
let micGainInputStream = null;
let settingsLevelRaf = null;
let settingsLevelAnalyser = null;
let callParticipantsRenderSignature = '';
let callConnectingOverlayTimeout = null;
let callLeaveBeaconBound = false;
let currentUserInActiveCall = false;
let incomingCallWaitingCandidate = null;
let compactOutgoingRingingCallId = 0;
let outgoingPrivateRingingLabelInterval = null;
let outgoingPrivateRingingLabelElement = null;
let outgoingPrivateRingingLabelQueue = [];
let callSignalRequest = null;
let callSignalGeneration = 0;
let screenShareRequest = null;
let startingVoiceCall = false;
let callTurnServer = null;
let callTurnRefreshAt = Infinity;
const GROUP_MEMBER_CALL_INDICATOR_STICKY_MS = 6000;
let groupMemberCallIndicatorSnapshot = {
    chatId: 0,
    participantIds: new Set(),
    updatedAt: 0
};
const OUTGOING_PRIVATE_RINGING_LABEL_INTERVAL_MS = 3000;
const OUTGOING_PRIVATE_RINGING_FUN_LABELS = [
    'ringing_wagging',
    'ringing_barking',
    'ringing_booping',
    'ringing_pouncing'
];

function callText(key, parameters = {}) {
    const labels = window.CAUSETTE_CALLS?.labels;
    const label = Object.hasOwn(labels ?? {}, key) ? labels[key] : window.CAUSETTE_UI?.labels?.unexpected_error ?? '';
    return label.replace(/\{([a-z_]+)\}/g,
        (token, name) => Object.hasOwn(parameters, name) ? String(parameters[name]) : token);
}

function callPath(path) {
    return (window.CAUSETTE_CALLS?.basePath || '') + path;
}

function currentCallIceServers() {
    const stun = window.CAUSETTE_CALLS?.iceServers || [];
    return callTurnServer ? [...stun, callTurnServer] : stun;
}

function applyCallTurnTicket(ticket) {
    const server = ticket?.server ?? null;
    const delay = Number(ticket?.refresh_after_seconds);
    if (server !== null && (!Array.isArray(server.urls) || typeof server.username !== 'string'
        || typeof server.credential !== 'string' || !Number.isFinite(delay) || delay < 60 || delay > 1800)) {
        return;
    }

    callTurnRefreshAt = server ? Date.now() + delay * 1000 : Infinity;
    if (JSON.stringify(callTurnServer) === JSON.stringify(server)) return;

    callTurnServer = server;
    for (const connection of callPeerConnections.values()) {
        try {
            connection.setConfiguration({ ...connection.getConfiguration(), iceServers: currentCallIceServers() });
        } catch {
            // The next connection or ICE gathering can still use the new credentials.
        }
    }
}

function shuffleValues(values) {
    const shuffled = [...values];
    for (let index = shuffled.length - 1; index > 0; index -= 1) {
        const randomIndex = Math.floor(Math.random() * (index + 1));
        [shuffled[index], shuffled[randomIndex]] = [shuffled[randomIndex], shuffled[index]];
    }

    return shuffled;
}

function stopOutgoingPrivateRingingLabelCycle() {
    if (outgoingPrivateRingingLabelInterval) {
        clearInterval(outgoingPrivateRingingLabelInterval);
        outgoingPrivateRingingLabelInterval = null;
    }

    outgoingPrivateRingingLabelElement = null;
    outgoingPrivateRingingLabelQueue = [];
}

function getNextOutgoingPrivateRingingLabel() {
    if (outgoingPrivateRingingLabelQueue.length === 0) {
        outgoingPrivateRingingLabelQueue = shuffleValues(OUTGOING_PRIVATE_RINGING_FUN_LABELS);
        return uiText('ringing');
    }

    return callText(outgoingPrivateRingingLabelQueue.shift());
}

function startOutgoingPrivateRingingLabelCycle(labelElement) {
    if (!labelElement) return;

    if (outgoingPrivateRingingLabelInterval && outgoingPrivateRingingLabelElement === labelElement) {
        return;
    }

    stopOutgoingPrivateRingingLabelCycle();
    outgoingPrivateRingingLabelElement = labelElement;
    labelElement.textContent = uiText('ringing');

    outgoingPrivateRingingLabelInterval = setInterval(() => {
        if (!outgoingPrivateRingingLabelElement) {
            stopOutgoingPrivateRingingLabelCycle();
            return;
        }

        outgoingPrivateRingingLabelElement.textContent = getNextOutgoingPrivateRingingLabel();
    }, OUTGOING_PRIVATE_RINGING_LABEL_INTERVAL_MS);
}

function applyVoiceCallButtonState() {
    const voiceCallButton = document.getElementById('start-voice-call-button');
    if (!voiceCallButton) return;

    const canStartCalls = !currentChat || currentChat.can_start_calls !== false;
    const inActiveCall = (currentChat && currentChat.user_in_active_call === true) || currentUserInActiveCall;

    voiceCallButton.classList.toggle('hidden', inActiveCall);
    voiceCallButton.disabled = inActiveCall || !canStartCalls;
    voiceCallButton.classList.toggle('opacity-50', !inActiveCall && !canStartCalls);
    voiceCallButton.classList.toggle('cursor-not-allowed', !inActiveCall && !canStartCalls);
    voiceCallButton.setAttribute('title', callText(canStartCalls ? 'start_call' : 'cannot_call_banned_user'));
}

function setChatUserInActiveCall(inActiveCall) {
    const isInActiveCall = Boolean(inActiveCall);
    currentUserInActiveCall = isInActiveCall;

    if (currentChat) {
        currentChat.user_in_active_call = isInActiveCall;
    }

    applyVoiceCallButtonState();
    refreshGroupMemberActionMenus();
}

function canPokeInCurrentGroup() {
    return Boolean(currentCallId && localStream && currentChat?.type === 'group'
        && Number(globalCallContext?.chat_id) === Number(currentChat.id));
}

async function pokeGroupMember(userId, username) {
    if (!canPokeInCurrentGroup()) return;
    const targetUserId = Number(userId || 0);

    // Derive chat context from state first, then DOM as a safe fallback.
    let chatId = Number(currentChat?.id || 0);
    let chatType = normalizeChatType(currentChat?.type || '');
    if (chatId <= 0) {
        const chatView = document.getElementById('chat-view');
        chatId = Number(chatView?.dataset?.chatId || 0);
        chatType = normalizeChatType(chatView?.dataset?.chatType || '');
    }

    if (chatId <= 0) {
        showToast(uiText('chat_id_missing'), 'error');
        return;
    }

    if (chatType !== 'group') {
        showToast(uiText('poke_is_only_available_in_group_chats'), 'error');
        return;
    }

    if (targetUserId <= 0) {
        showToast(uiText('invalid_user_selected'), 'error');
        return;
    }

    const memberNode = document.querySelector(`[data-group-member-user-id="${targetUserId}"]`);
    const targetIsInCall = memberNode?.getAttribute('data-group-member-in-call') === '1';
    if (targetIsInCall) {
        showToast(callText('peer_already_joined', { name: username || callText('participant') }), 'info');
        return;
    }

    const result = await postForm('/api/calls/poke', {
        csrf_token: getCsrfToken(),
        chat_id: String(chatId),
        target_user_id: String(targetUserId)
    });

    if (result?.success) {
        showToast(callText('poke_sent', { name: username || callText('participant') }), 'success');
        return;
    }

    showToast(result?.error || uiText('unable_to_send_poke'), 'error');
}

window.pokeGroupMember = pokeGroupMember;

function consumePokeJoinIntentFromUrl() {
    const params = new URLSearchParams(window.location.search || '');
    if (params.get('join_call') !== '1') {
        return null;
    }

    const joinSource = String(params.get('join_source') || '').trim().toLowerCase();
    if (joinSource && joinSource !== 'poke') {
        return null;
    }

    const expectedCallId = Number(params.get('call_id') || 0);

    params.delete('join_call');
    params.delete('join_source');
    params.delete('call_id');

    const nextQuery = params.toString();
    const nextUrl = `${window.location.pathname}${nextQuery ? `?${nextQuery}` : ''}${window.location.hash || ''}`;
    window.history.replaceState({}, '', nextUrl);

    return {
        expectedCallId: Number.isFinite(expectedCallId) && expectedCallId > 0 ? expectedCallId : 0
    };
}

async function maybeJoinGroupCallFromPokeIntent() {
    const intent = consumePokeJoinIntentFromUrl();
    if (!intent || !currentChat) {
        return;
    }

    const chatType = normalizeChatType(currentChat?.type || '');
    if (chatType !== 'group') {
        return;
    }

    const alreadyInCall = Boolean(currentChat.user_in_active_call) || Boolean(currentUserInActiveCall) || Number(currentCallId || 0) > 0;
    if (alreadyInCall) {
        return;
    }

    let activeCall = null;
    try {
        const response = await fetch(callPath(`/api/calls/active/${Number(currentChat.id || 0)}`));
        const payload = await response.json();
        activeCall = payload?.call || null;
    } catch {
        activeCall = null;
    }

    const activeCallId = Number(activeCall?.id || 0);
    if (activeCallId <= 0) {
        showToast(uiText('that_call_already_ended'), 'info');
        return;
    }

    if (intent.expectedCallId > 0 && intent.expectedCallId !== activeCallId) {
        showToast(uiText('that_call_already_ended'), 'info');
        return;
    }

    if (Number(activeCall?.current_user_joined || 0) > 0) {
        setChatUserInActiveCall(true);
        return;
    }

    await startVoiceCall({ showJoinConnectingOverlay: true, joiningOverlayMode: 'connecting' });
}

window.maybeJoinGroupCallFromPokeIntent = maybeJoinGroupCallFromPokeIntent;

function hideCallConnectingOverlay() {
    if (callConnectingOverlayTimeout) {
        clearTimeout(callConnectingOverlayTimeout);
        callConnectingOverlayTimeout = null;
    }

    const overlay = document.getElementById('call-connecting-overlay');
    const title = document.getElementById('call-connecting-overlay-title');
    const subtitle = document.getElementById('call-connecting-overlay-subtitle');
    if (overlay) {
        overlay.classList.add('hidden');
    }
    if (title) {
        title.textContent = uiText('connecting_call');
    }
    if (subtitle) {
        subtitle.textContent = uiText('please_wait');
    }
}

function showCallConnectingOverlay(options = {}) {
    const overlay = document.getElementById('call-connecting-overlay');
    const title = document.getElementById('call-connecting-overlay-title');
    const subtitle = document.getElementById('call-connecting-overlay-subtitle');
    if (!overlay) return;

    hideCallConnectingOverlay();

    const mode = String(options.mode || 'connecting').toLowerCase();
    const overlayTitle = mode === 'reconnecting' ? callText('reconnecting_call') : uiText('connecting_call');
    if (title) {
        title.textContent = overlayTitle;
    }
    if (subtitle) {
        subtitle.textContent = uiText('please_wait');
    }

    overlay.classList.remove('hidden');

    const safeDuration = Math.max(0, Number(options.durationMs || 3000));
    callConnectingOverlayTimeout = setTimeout(() => {
        hideCallConnectingOverlay();
    }, safeDuration);
}

function setIncomingCallWaitingOverlayBusy(isBusy) {
    const declineButton = document.getElementById('incoming-call-waiting-decline-btn');
    const switchButton = document.getElementById('incoming-call-waiting-switch-btn');
    const nextBusy = Boolean(isBusy);

    if (declineButton) {
        declineButton.disabled = nextBusy;
        declineButton.classList.toggle('opacity-60', nextBusy);
        declineButton.classList.toggle('cursor-not-allowed', nextBusy);
    }
    if (switchButton) {
        switchButton.disabled = nextBusy;
        switchButton.classList.toggle('opacity-60', nextBusy);
        switchButton.classList.toggle('cursor-not-allowed', nextBusy);
    }
}

function hideIncomingCallWaitingOverlay() {
    const overlay = document.getElementById('incoming-call-waiting-overlay');
    if (overlay) {
        overlay.classList.add('hidden');
    }

    incomingCallWaitingCandidate = null;
    setIncomingCallWaitingOverlayBusy(false);
}

function showIncomingCallWaitingOverlay(call) {
    const safeCallId = Number(call?.id || 0);
    if (safeCallId <= 0) {
        hideIncomingCallWaitingOverlay();
        return;
    }

    const overlay = document.getElementById('incoming-call-waiting-overlay');
    if (!overlay) return;

    incomingCallWaitingCandidate = {
        id: safeCallId,
        chat_id: Number(call?.chat_id || 0),
        chat_type: normalizeChatType(call?.chat_type || 'personal')
    };

    overlay.classList.remove('hidden');
    setIncomingCallWaitingOverlayBusy(false);
}

async function declineIncomingCallById(callId) {
    const declinedId = Number(callId || 0);
    if (declinedId <= 0) {
        return { success: false, ended: false };
    }

    declinedCallId = declinedId;
    stopCallRingingAudio();


    const result = await postForm('/api/calls/decline', {
        csrf_token: getCsrfToken(),
        call_id: String(declinedId)
    });

    if (!result.success) {
        showToast(result.error || uiText('unable_to_decline_call'), 'error');
        return { success: false, ended: false };
    }

    const ended = Number(result.ended || 0) > 0;
    if (ended) {
        lastIncomingCallAlertId = 0;
        latestChatCallId = 0;
    }

    return { success: true, ended };
}

async function declineIncomingCallWaiting() {
    const pendingCallId = Number(incomingCallWaitingCandidate?.id || 0);
    if (pendingCallId <= 0) {
        hideIncomingCallWaitingOverlay();
        return;
    }

    setIncomingCallWaitingOverlayBusy(true);
    const result = await declineIncomingCallById(pendingCallId);
    setIncomingCallWaitingOverlayBusy(false);

    if (result.success) {
        hideIncomingCallWaitingOverlay();
        refreshGlobalCallState({ force: true }).catch(() => {});
    }
}

async function switchToIncomingCallWaiting() {
    const pendingCall = incomingCallWaitingCandidate;
    const pendingCallId = Number(pendingCall?.id || 0);
    if (pendingCallId <= 0) {
        hideIncomingCallWaitingOverlay();
        return;
    }

    setIncomingCallWaitingOverlayBusy(true);

    const activeCallId = Number(currentCallId || 0);
    if (activeCallId > 0) {
        await postForm('/api/calls/end', {
            csrf_token: getCsrfToken(),
            call_id: String(activeCallId)
        }).catch(() => {});

        await cleanupLocalCallSession({ restorePresence: false });
        setChatUserInActiveCall(false);
    }

    declinedCallId = 0;
    lastIncomingCallAlertId = pendingCallId;
    latestChatCallId = pendingCallId;
    ensureCurrentChatContext(pendingCall);
    hideIncomingCallWaitingOverlay();
    await startVoiceCall({ joiningOverlayMode: 'reconnecting', showJoinConnectingOverlay: true });
    refreshGlobalCallState({ force: true }).catch(() => {});
}

function normalizeCallOverlayMode(mode) {
    return mode === 'hidden' || mode === 'half' || mode === 'full' ? mode : 'full';
}

function persistCallOverlayMode(mode, callId = null) {
    const safeCallId = Number(callId || currentCallId || globalCallContext?.id || 0);
    if (safeCallId <= 0) {
        sessionStorage.removeItem(CALL_OVERLAY_STORAGE_KEY);
        return;
    }

    const payload = {
        call_id: safeCallId,
        mode: normalizeCallOverlayMode(mode),
        updated_at: Date.now()
    };

    sessionStorage.setItem(CALL_OVERLAY_STORAGE_KEY, JSON.stringify(payload));
}

function clearPersistedCallOverlayMode() {
    sessionStorage.removeItem(CALL_OVERLAY_STORAGE_KEY);
}

function readPersistedCallOverlayMode(callId = null) {
    try {
        const raw = sessionStorage.getItem(CALL_OVERLAY_STORAGE_KEY);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        const persistedCallId = Number(parsed?.call_id || 0);
        if (persistedCallId <= 0) return null;

        const expectedCallId = Number(callId || 0);
        if (expectedCallId > 0 && persistedCallId !== expectedCallId) return null;

        return normalizeCallOverlayMode(parsed?.mode);
    } catch {
        return null;
    }
}

function clearStalePersistedCallOverlayMode(activeCallId = null) {
    try {
        const raw = sessionStorage.getItem(CALL_OVERLAY_STORAGE_KEY);
        if (!raw) return;

        const parsed = JSON.parse(raw);
        const persistedCallId = Number(parsed?.call_id || 0);
        const safeActiveCallId = Number(activeCallId || 0);

        if (persistedCallId <= 0 || safeActiveCallId <= 0 || persistedCallId !== safeActiveCallId) {
            clearPersistedCallOverlayMode();
        }
    } catch {
        clearPersistedCallOverlayMode();
    }
}

function persistActiveCallSession(call = null) {
    const safeCall = call || {};
    const safeCallId = Number(safeCall.call_id || safeCall.id || currentCallId || 0);
    const safeChatId = Number(safeCall.chat_id || currentChat?.id || globalCallContext?.chat_id || 0);
    if (safeCallId <= 0 || safeChatId <= 0) {
        sessionStorage.removeItem(CALL_SESSION_STORAGE_KEY);
        return;
    }

    const payload = {
        call_id: safeCallId,
        chat_id: safeChatId,
        chat_type: String(safeCall.chat_type || currentChat?.type || globalCallContext?.chat_type || 'personal'),
        started_at: String(safeCall.started_at || globalCallContext?.started_at || ''),
        started_by: Number(safeCall.started_by || globalCallContext?.started_by || 0),
        participant_count: Math.max(0, Number(safeCall.participant_count || globalCallContext?.participant_count || 0)),
        current_user_joined: Number(safeCall.current_user_joined || globalCallContext?.current_user_joined || 0) > 0 ? 1 : 0,
        signal_cursor: Number(callSignalCursor || 0),
        updated_at: Date.now()
    };

    sessionStorage.setItem(CALL_SESSION_STORAGE_KEY, JSON.stringify(payload));
}

function clearActiveCallSession() {
    sessionStorage.removeItem(CALL_SESSION_STORAGE_KEY);
    clearPersistedCallOverlayMode();
    globalCallContext = null;
}

function readPersistedActiveCallSession() {
    try {
        const raw = sessionStorage.getItem(CALL_SESSION_STORAGE_KEY);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        const callId = Number(parsed?.call_id || 0);
        const chatId = Number(parsed?.chat_id || 0);
        if (callId <= 0 || chatId <= 0) return null;
        return parsed;
    } catch {
        return null;
    }
}

function setGlobalCallContext(call) {
    if (!call) {
        globalCallContext = null;
        return;
    }

    globalCallContext = {
        id: Number(call.id || call.call_id || 0),
        chat_id: Number(call.chat_id || 0),
        chat_type: normalizeChatType(call.chat_type || 'personal'),
        started_at: String(call.started_at || ''),
        started_by: Number(call.started_by || 0),
        started_by_username: String(call.started_by_username || ''),
        participant_count: Math.max(0, Number(call.participant_count || 0)),
        current_user_joined: Number(call.current_user_joined || 0) > 0 ? 1 : 0
    };
}

function getIncomingCallerUsername() {
    const fromCallContext = String(globalCallContext?.started_by_username || '').trim();
    if (fromCallContext) {
        return fromCallContext;
    }

    const fromPeer = String(peerUsername || '').trim();
    if (fromPeer) {
        return fromPeer;
    }

    return '';
}

function ensureCurrentChatContext(call) {
    const safeChatId = Number(call?.chat_id || globalCallContext?.chat_id || 0);
    if (safeChatId <= 0) return;

    if (!currentChat || Number(currentChat.id || 0) !== safeChatId) {
        currentChat = {
            id: safeChatId,
            type: normalizeChatType(call?.chat_type || globalCallContext?.chat_type || 'personal'),
            can_start_calls: true,
            can_send_messages: true,
            message_restriction_reason: ''
        };
    }
}

function parseActiveCallParticipantIds(call) {
    const raw = String(call?.participant_user_ids || '').trim();
    if (!raw) return new Set();

    return new Set(
        raw
            .split(',')
            .map((value) => Number(value))
            .filter((value) => Number.isFinite(value) && value > 0)
    );
}

function updateGroupMemberCallIndicators(activeCall) {
    const chatView = document.getElementById('chat-view');
    const renderedChatId = Number(chatView?.dataset?.chatId || 0);
    const renderedChatType = normalizeChatType(chatView?.dataset?.chatType || 'personal');

    if (renderedChatId <= 0 || renderedChatType !== 'group') {
        return;
    }

    const memberNodes = document.querySelectorAll('[data-group-member-user-id]');
    if (!memberNodes.length) {
        return;
    }

    const activeChatId = Number(activeCall?.chat_id || 0);
    const now = Date.now();
    let participantIds = new Set();

    if (activeChatId > 0 && activeChatId === renderedChatId) {
        participantIds = parseActiveCallParticipantIds(activeCall);
        groupMemberCallIndicatorSnapshot = {
            chatId: renderedChatId,
            participantIds: new Set(participantIds),
            updatedAt: now
        };
    } else {
        const canUseSnapshot = groupMemberCallIndicatorSnapshot.chatId === renderedChatId
            && (now - Number(groupMemberCallIndicatorSnapshot.updatedAt || 0)) <= GROUP_MEMBER_CALL_INDICATOR_STICKY_MS;
        if (canUseSnapshot) {
            participantIds = new Set(groupMemberCallIndicatorSnapshot.participantIds || []);
        }
    }

    memberNodes.forEach((node) => {
        const userId = Number(node.getAttribute('data-group-member-user-id') || 0);
        const isInCall = userId > 0 && participantIds.has(userId);
        const wasInCall = node.getAttribute('data-group-member-in-call') === '1';
        if (wasInCall === isInCall) {
            return;
        }
        node.classList.toggle('border-b-2', isInCall);
        node.classList.toggle('border-b-emerald-400', isInCall);
        node.setAttribute('data-group-member-in-call', isInCall ? '1' : '0');
    });
}

function bindGlobalCallBarInteractions() {
    const callBar = document.getElementById('chat-call-status-bar');
    if (!callBar || callBar.dataset.bound === '1') return;
    callBar.dataset.bound = '1';

    callBar.addEventListener('click', (e) => {
        if (
            currentCallId &&
            callOverlayMode === 'hidden' &&
            !e.target.closest('#accept-call-btn') &&
            !e.target.closest('#decline-call-btn') &&
            !e.target.closest('#join-call-btn') &&
            !e.target.closest('#exit-call-btn') &&
            !e.target.closest('#end-ringing-call-btn')
        ) {
            setCallOverlayMode('full');
        }
    });
}

function setChatCallEnabled(enabled) {
    const isEnabled = Boolean(enabled);

    if (currentChat) {
        currentChat.can_start_calls = isEnabled;
    }

    applyVoiceCallButtonState();
}

function getCallExitButtonLabel() {
    const callChatType = normalizeChatType(currentChat?.type || globalCallContext?.chat_type || 'personal');
    return callText(callChatType === 'group' ? 'leave_group_call' : 'end_call');
}


function setChatCallStatusBar(state, incomingAlert = false) {
    const bar = document.getElementById('chat-call-status-bar');
    const label = document.getElementById('chat-call-status-label');
    const acceptBtn = document.getElementById('accept-call-btn');
    const declineBtn = document.getElementById('decline-call-btn');
    const joinBtn = document.getElementById('join-call-btn');
    const exitBtn = document.getElementById('exit-call-btn');
    const endRingingBtn = document.getElementById('end-ringing-call-btn');
    const showHint = document.getElementById('chat-call-show-overlay-hint');
    if (!bar || !label) return;
    callDurationBarState = state || null;
    const isOutgoingRinging = state === 'ringing' && !incomingAlert;

    bar.classList.remove(
        'hidden',
        'animate-pulse',
        'bg-emerald-500/20',
        'border-emerald-500/50',
        'text-emerald-200',
        'bg-zinc-700/50',
        'border-zinc-600',
        'text-zinc-200',
        'bg-amber-500/20',
        'border-amber-500/50',
        'text-amber-200',
        'border-transparent'
    );

    if (state !== 'ringing' && state !== 'active' && state !== 'muted' && state !== 'joinable') {
        stopOutgoingPrivateRingingLabelCycle();
        label.textContent = '';
        bar.classList.add('hidden', 'border-transparent');
        acceptBtn?.classList.add('hidden');
        declineBtn?.classList.add('hidden');
        joinBtn?.classList.add('hidden');
        exitBtn?.classList.add('hidden');
        endRingingBtn?.classList.add('hidden');
        showHint?.classList.add('hidden');
        bar.style.cursor = '';
        bar.title = '';
        updateCallDurationUI();
        return;
    }

    const showJoinAction = state === 'joinable';
    const showCallActions = state === 'ringing' && incomingAlert;
    const showOutgoingEndAction = state === 'ringing' && !incomingAlert;
    const showExitAction = state === 'active' || state === 'muted';
    acceptBtn?.classList.toggle('hidden', !showCallActions);
    declineBtn?.classList.toggle('hidden', !showCallActions);
    joinBtn?.classList.toggle('hidden', !showJoinAction);
    exitBtn?.classList.toggle('hidden', !showExitAction);
    if (exitBtn) {
        const exitLabel = getCallExitButtonLabel();
        exitBtn.textContent = exitLabel;
        exitBtn.title = exitLabel;
    }
    endRingingBtn?.classList.toggle('hidden', !showOutgoingEndAction);
    bar.classList.toggle('animate-pulse', isOutgoingRinging);

    // Show "open overlay" hint when overlay is hidden and call is active/muted
    const overlayIsHidden = callOverlayMode === 'hidden';
    const isActiveCall = state === 'active' || state === 'muted';
    if (showHint) showHint.classList.toggle('hidden', !(overlayIsHidden && isActiveCall));
    bar.style.cursor = (overlayIsHidden && isActiveCall) ? 'pointer' : '';
    bar.title = (overlayIsHidden && isActiveCall) ? callText('show_call_screen') : '';

    if (state === 'ringing') {
        const isPersonal = normalizeChatType(currentChat?.type || globalCallContext?.chat_type || 'personal') === 'personal';
        if (incomingAlert) {
            stopOutgoingPrivateRingingLabelCycle();
            const callerUsername = getIncomingCallerUsername();
            label.textContent = callerUsername ? callText('incoming_from', { name: callerUsername }) : uiText('incoming_call');
        } else if (isPersonal) {
            startOutgoingPrivateRingingLabelCycle(label);
        } else {
            stopOutgoingPrivateRingingLabelCycle();
            label.textContent = uiText('ringing');
        }
        bar.classList.add('bg-zinc-700/50', 'border-zinc-600', 'text-zinc-200');
        updateCallDurationUI();
        return;
    }

    if (state === 'joinable') {
        stopOutgoingPrivateRingingLabelCycle();
        label.textContent = uiText('call_in_progress');
        bar.classList.add('bg-emerald-500/20', 'border-emerald-500/50', 'text-emerald-200');
        updateCallDurationUI();
        return;
    }

    if (state === 'muted') {
        stopOutgoingPrivateRingingLabelCycle();
        label.textContent = uiText('call_muted');
        bar.classList.add('bg-amber-500/20', 'border-amber-500/50', 'text-amber-200');
        updateCallDurationUI();
        return;
    }

    stopOutgoingPrivateRingingLabelCycle();
    label.textContent = uiText('call_in_progress');
    bar.classList.add('bg-emerald-500/20', 'border-emerald-500/50', 'text-emerald-200');
    updateCallDurationUI();
}

function formatCallDurationLabel(totalSeconds) {
    const safeTotalSeconds = Math.max(0, Math.floor(Number(totalSeconds || 0)));
    const hours = Math.floor(safeTotalSeconds / 3600);
    const minutes = Math.floor((safeTotalSeconds % 3600) / 60);
    const seconds = safeTotalSeconds % 60;

    if (hours > 0) {
        return `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
    }

    return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
}

function parseCallStartedAtMs(startedAt) {
    if (typeof startedAt === 'number' && Number.isFinite(startedAt) && startedAt > 0) {
        return startedAt > 1e12 ? Math.floor(startedAt) : Math.floor(startedAt * 1000);
    }

    const raw = String(startedAt || '').trim();
    if (!raw) return 0;

    if (/^\d+$/.test(raw)) {
        const numeric = Number(raw);
        if (Number.isFinite(numeric) && numeric > 0) {
            return numeric > 1e12 ? Math.floor(numeric) : Math.floor(numeric * 1000);
        }
    }

    const withTimeSeparator = raw.includes('T') ? raw : raw.replace(' ', 'T');
    const hasTimezone = /(?:Z|[+\-]\d{2}:?\d{2})$/i.test(withTimeSeparator);
    const normalized = hasTimezone ? withTimeSeparator : `${withTimeSeparator}Z`;
    const parsed = Date.parse(normalized);
    return Number.isFinite(parsed) ? parsed : 0;
}

function updateCallDurationUI() {
    const overlayDuration = document.getElementById('call-overlay-duration');
    const barDuration = document.getElementById('chat-call-status-duration');
    const activeChatType = normalizeChatType(currentChat?.type || globalCallContext?.chat_type || 'personal');
    const isGroupCall = activeChatType === 'group';

    if (isGroupCall) {
        if (overlayDuration) {
            overlayDuration.textContent = '00:00';
            overlayDuration.classList.add('hidden');
        }
        if (barDuration) {
            barDuration.textContent = '00:00';
            barDuration.classList.add('hidden');
        }
        return;
    }

    const hasStart = Number(callDurationStartedAtMs || 0) > 0;

    if (!hasStart) {
        if (overlayDuration) {
            overlayDuration.textContent = '00:00';
            overlayDuration.classList.add('hidden');
        }
        if (barDuration) {
            barDuration.textContent = '00:00';
            barDuration.classList.add('hidden');
        }
        return;
    }

    const elapsedSeconds = Math.max(0, Math.floor((Date.now() - callDurationStartedAtMs) / 1000));
    const label = formatCallDurationLabel(elapsedSeconds);

    if (overlayDuration) {
        overlayDuration.textContent = label;
        overlayDuration.classList.toggle('hidden', Number(currentCallId || 0) <= 0);
    }

    const showBarDuration = callDurationBarState === 'active' || callDurationBarState === 'muted';
    if (barDuration) {
        barDuration.textContent = label;
        barDuration.classList.toggle('hidden', !showBarDuration);
    }
}

function startCallDurationCounter(startedAt = null) {
    const parsedStartedAtMs = parseCallStartedAtMs(startedAt);
    if (parsedStartedAtMs > 0) {
        callDurationStartedAtMs = parsedStartedAtMs;
    } else if (!callDurationStartedAtMs) {
        callDurationStartedAtMs = Date.now();
    }

    if (callDurationTickInterval) {
        clearInterval(callDurationTickInterval);
        callDurationTickInterval = null;
    }

    updateCallDurationUI();
    callDurationTickInterval = setInterval(() => {
        updateCallDurationUI();
    }, 1000);
}

function stopCallDurationCounter() {
    if (callDurationTickInterval) {
        clearInterval(callDurationTickInterval);
        callDurationTickInterval = null;
    }

    callDurationStartedAtMs = 0;
    callDurationBarState = null;
    updateCallDurationUI();
}

function getChatCallState(call) {
    const callId = Number(call?.id || 0);
    if (!Number.isFinite(callId) || callId <= 0) {
        return { state: null, callId: 0, ringingDirection: null, incomingAlert: false };
    }

    const chatType = normalizeChatType(call?.chat_type || currentChat?.type || globalCallContext?.chat_type || 'personal');
    const isGroupCall = chatType === 'group';
    const participantCount = Math.max(0, Number(call?.participant_count || 0));
    const startedBy = Number(call?.started_by || 0);
    const me = Number(currentUserId || 0);
    const safeCurrentCallId = Number(currentCallId || 0);
    const shouldInferCurrentUserJoined = Number.isFinite(safeCurrentCallId)
        && safeCurrentCallId > 0
        && safeCurrentCallId === callId
        && participantCount > 0;
    const currentUserJoined = Number(call?.current_user_joined || 0) > 0 || shouldInferCurrentUserJoined;
    const incomingAlert = !isGroupCall && startedBy > 0 && me > 0 && startedBy !== me && !currentUserJoined;

    if (!currentUserJoined) {
        if (isGroupCall) {
            return {
                state: participantCount > 0 ? 'joinable' : null,
                callId,
                ringingDirection: null,
                incomingAlert: false
            };
        }

        if (callId === declinedCallId) {
            return {
                state: null,
                callId,
                ringingDirection: null,
                incomingAlert: false
            };
        }

        return {
            state: 'ringing',
            callId,
            ringingDirection: incomingAlert ? 'incoming' : 'outgoing',
            incomingAlert
        };
    }

    if (participantCount <= 1) {
        if (isGroupCall) {
            const isLocalMutedGroupCall = Boolean(isMuted)
                && Number.isFinite(safeCurrentCallId)
                && safeCurrentCallId > 0
                && safeCurrentCallId === callId;

            return {
                state: isLocalMutedGroupCall ? 'muted' : 'active',
                callId,
                ringingDirection: null,
                incomingAlert: false
            };
        }

        // If the current user has already accepted this call as the callee (currentCallId matches
        // and isCallOfferer is false), treat as active even if participant_count hasn't caught up
        // yet on the server, so the ringtone isn't restarted on every poll cycle.
        if (safeCurrentCallId > 0 && safeCurrentCallId === callId && !isCallOfferer) {
            return { state: 'active', callId, ringingDirection: null, incomingAlert: false };
        }
        return {
            state: 'ringing',
            callId,
            ringingDirection: incomingAlert ? 'incoming' : 'outgoing',
            incomingAlert
        };
    }

    const isLocalMutedCall = Boolean(isMuted)
        && Number.isFinite(safeCurrentCallId)
        && safeCurrentCallId > 0
        && safeCurrentCallId === callId;

    return {
        state: isLocalMutedCall ? 'muted' : 'active',
        callId,
        ringingDirection: null,
        incomingAlert: false
    };
}

function ensureCallRingingAudio() {
    if (callRingingAudio) {
        return callRingingAudio;
    }

    callRingingAudio = new Audio(callPath('/assets/sounds/callringing.wav'));
    callRingingAudio.preload = 'auto';
    callRingingAudio.loop = true;
    return callRingingAudio;
}

function shouldSuppressNotificationSoundsDuringCall(call = null) {
    const safeCurrentCallId = Number(currentCallId || 0);
    if (Number.isFinite(safeCurrentCallId) && safeCurrentCallId > 0 && localStream) {
        return true;
    }

    const candidateCall = call || globalCallContext;
    if (!candidateCall) {
        return false;
    }

    const state = getChatCallState(candidateCall).state;
    return state === 'active' || state === 'muted';
}

function startCallRingingAudio(direction) {
    const nextDirection = direction === 'incoming' ? 'incoming' : 'outgoing';
    if (nextDirection === 'outgoing' && !window.NOTIFICATION_SOUND_OUTGOING_CALL_RING_ENABLED) {
        return;
    }
    if (callRingingDirection === nextDirection && callRingingAudio && !callRingingAudio.paused) {
        return;
    }

    const audio = ensureCallRingingAudio();
    callRingingDirection = nextDirection;
    if (typeof stopAllNotificationSounds === 'function') {
        stopAllNotificationSounds();
    }
    audio.currentTime = 0;
    audio.play().catch(() => {});
}

function stopCallRingingAudio() {
    callRingingDirection = null;
    if (!callRingingAudio) return;
    callRingingAudio.pause();
    callRingingAudio.currentTime = 0;
}

async function cleanupLocalCallSession(options = {}) {
    const restorePresence = options.restorePresence !== false;
    currentCameraQuality = null;
    hideCallConnectingOverlay();
    hideIncomingCallWaitingOverlay();

    screenShareRequest = null;
    if (screenStream) {
        screenStream.getTracks().forEach(track => track.stop());
        screenStream = null;
    }
    isScreenSharing = false;
    const screenVideo = document.getElementById('screen-share-video');
    if (screenVideo) {
        screenVideo.srcObject = null;
    }
    closeScreenShareModal();

    if (localStream) {
        localStream.getTracks().forEach(track => track.stop());
    }
    teardownMicGainPipeline();
    stopSettingsLevelMeter();

    const callIdBeforeCleanup = Number(currentCallId || 0);
    localStream = null;
    currentCallId = null;
    callTurnServer = null;
    callTurnRefreshAt = Infinity;
    isMuted = false;
    isVideoEnabled = false;
    localCameraStartedAtMs = 0;
    localScreenShareStartedAtMs = 0;
    hadCallPeerConnected = false;
    compactOutgoingRingingCallId = 0;
    remoteHasVideo = false;
    remoteIsScreenSharing = false;
    remoteSpotlighted = false;
    peerUsername = '';
    localPipMode = 'screen-main';
    // Suppress ringing for this call ID after cleanup so a race-condition poll
    // can't restart the ringtone once the local session has ended.
    if (callIdBeforeCleanup > 0) {
        declinedCallId = callIdBeforeCleanup;
    }
    stopCallSignalPolling();
    if (leftAloneCallEndTimeout) {
        clearTimeout(leftAloneCallEndTimeout);
        leftAloneCallEndTimeout = null;
    }
    callSignalCursor = 0;

    callPeerConnections.forEach((pc) => {
        try { pc.close(); } catch (e) {}
    });
    callPeerConnections.clear();
    callPeerStates.clear();

    stopLocalSpeakingDetection();
    stopAllRemoteSpeakingDetection();

    remoteAudioElements.forEach((audioEl) => {
        if (audioEl?.parentNode) {
            audioEl.parentNode.removeChild(audioEl);
        }
    });
    remoteAudioElements.clear();
    activeRemotePeerId = 0;
    selfFocusPreferredPrimaryType = '';

    if (peerConnection) {
        peerConnection.close();
        peerConnection = null;
    }
    const remoteCameraVideo = document.getElementById('remote-camera-video');
    if (remoteCameraVideo) remoteCameraVideo.srcObject = null;
    const remoteScreenVideo = document.getElementById('remote-screen-video');
    if (remoteScreenVideo) remoteScreenVideo.srcObject = null;
    document.querySelectorAll('.js-call-participant-tile').forEach((tile) => tile.remove());
    const participantsList = document.getElementById('call-participants-list');
    participantsList?.replaceChildren();
    callParticipantsRenderSignature = '';
    isCallOfferer = false;
    appliedPeerIceCandidatesCount = 0;
    peerAnswerApplied = false;
    peerOfferApplied = false;
    lastAppliedOfferSdp = null;
    lastAppliedAnswerSdp = null;
    initialSignalingComplete = false;
    setChatCallStatusBar(null);
    stopCallDurationCounter();
    stopCallRingingAudio();
    lastIncomingCallAlertId = 0;

    const muteButton = document.getElementById('mute-btn');
    if (muteButton) {
        muteButton.innerHTML = '<i class="fa fa-microphone"></i>';
        muteButton.classList.remove('bg-amber-700', 'border-amber-600');
        muteButton.classList.add('bg-zinc-800', 'border-zinc-700');
    }
    updateVideoButton();
    updateScreenShareButton();
    updateLocalPipLayout();
    updateRemoteUsernameLabel();
    callParticipantsPanelOpen = true;
    updateCallParticipantsPanelVisibility();

    // Hide overlay and restore layout
    const overlay = document.getElementById('call-overlay');
    if (overlay) {
        overlay.classList.add('hidden');
        overlay.classList.remove('call-overlay-half');
    }
    callOverlayMode = 'full';
    const appLayout = document.getElementById('app-layout');
    if (appLayout) { appLayout.style.marginTop = ''; appLayout.style.height = ''; }
    clearActiveCallSession();

    if (restorePresence) {
        await savePresenceStatus(selectedPresenceStatus, { silent: true });
    }
}

function syncCallRingingState(callState) {
    if (callState.state !== 'ringing') {
        stopCallRingingAudio();
        return;
    }

    if (callState.callId === declinedCallId) {
        stopCallRingingAudio();
        return;
    }

    startCallRingingAudio(callState.ringingDirection);

    if (callState.incomingAlert && callState.callId !== lastIncomingCallAlertId) {
        lastIncomingCallAlertId = callState.callId;
        showToast(uiText('incoming_call'), 'info');
        if (window.BROWSER_NOTIFICATIONS_ENABLED && typeof Notification !== 'undefined' && Notification.permission === 'granted') {
            new Notification(uiText('incoming_call'), { body: callText('incoming_notification_body') });
        }
    }
}

async function applyActiveCallSnapshot(activeCall, options = {}) {
    const callState = getChatCallState(activeCall || null);
    updateGroupMemberCallIndicators(activeCall || null);
    latestChatCallId = Number(callState?.callId || 0);
    clearStalePersistedCallOverlayMode(latestChatCallId);

    const safeCurrentCallId = Number(currentCallId || 0);
    const safeActiveCallId = Number(activeCall?.id || 0);
    const participantCount = Math.max(0, Number(activeCall?.participant_count || 0));
    const currentUserJoined = Number(activeCall?.current_user_joined || 0) > 0;
    const incomingCandidate = options.incomingCallCandidate || null;
    const incomingCandidateId = Number(incomingCandidate?.id || 0);
    const hasIncomingCandidate = incomingCandidateId > 0 && incomingCandidateId !== safeCurrentCallId;
    const incomingWhileBusy = safeCurrentCallId > 0
        && Boolean(localStream)
        && (
            (safeActiveCallId > 0 && safeActiveCallId !== safeCurrentCallId && callState.incomingAlert)
            || hasIncomingCandidate
        );

    if (incomingWhileBusy) {
        showIncomingCallWaitingOverlay(hasIncomingCandidate ? incomingCandidate : activeCall);
    } else {
        hideIncomingCallWaitingOverlay();
    }

    const locallyJoinedActiveCall = safeCurrentCallId > 0 && Boolean(localStream);
    setChatUserInActiveCall((currentUserJoined && safeActiveCallId > 0) || locallyJoinedActiveCall);

    // Read the persisted session NOW, before persistActiveCallSession() overwrites it below.
    // isReconnectingCall is true only if the user was previously joined to this exact call
    // (current_user_joined: 1 in the snapshot saved during the call). This lets us reconnect
    // after a beacon-triggered leave without auto-joining callers who were never in the call.
    const priorPersistedSession = readPersistedActiveCallSession();
    const isReconnectingCall = Number(priorPersistedSession?.call_id || 0) === safeActiveCallId
        && Number(priorPersistedSession?.current_user_joined || 0) > 0;

    if (safeCurrentCallId > 0 && safeCurrentCallId === safeActiveCallId && participantCount >= 2) {
        hadCallPeerConnected = true;
    }

    const callEndedForCurrentUser = safeCurrentCallId > 0
        && !incomingWhileBusy
        && (!safeActiveCallId || (safeActiveCallId !== safeCurrentCallId && currentUserJoined));
    if (callEndedForCurrentUser) {
        await cleanupLocalCallSession({ restorePresence: true });
        return;
    }

    const leftAloneAfterConnected = safeCurrentCallId > 0
        && safeCurrentCallId === safeActiveCallId
        && normalizeChatType(activeCall?.chat_type || currentChat?.type || globalCallContext?.chat_type || 'personal') !== 'group'
        && currentUserJoined
        && participantCount <= 1
        && hadCallPeerConnected;

    if (leftAloneAfterConnected) {
        // Don't end the call immediately — a peer may have navigated/refreshed and is
        // reconnecting. Give them 20 seconds to rejoin before we tear down the call.
        if (!leftAloneCallEndTimeout) {
            const endCallId = safeCurrentCallId;
            leftAloneCallEndTimeout = setTimeout(async () => {
                leftAloneCallEndTimeout = null;
                if (Number(currentCallId || 0) === endCallId) {
                    await postForm('/api/calls/end', {
                        csrf_token: getCsrfToken(),
                        call_id: String(endCallId)
                    }).catch(() => {});
                    await cleanupLocalCallSession({ restorePresence: true });
                }
            }, 20000);
        }
    } else if (leftAloneCallEndTimeout) {
        // Peer rejoined — cancel the pending end-call.
        clearTimeout(leftAloneCallEndTimeout);
        leftAloneCallEndTimeout = null;
    }

    if (activeCall) {
        setGlobalCallContext(activeCall);
        persistActiveCallSession(activeCall);
        if (currentUserJoined && safeActiveCallId > 0 && normalizeChatType(activeCall?.chat_type || currentChat?.type || globalCallContext?.chat_type || 'personal') !== 'group') {
            startCallDurationCounter(activeCall?.started_at || globalCallContext?.started_at || null);
        } else if (safeCurrentCallId <= 0) {
            stopCallDurationCounter();
        }
    } else if (!safeCurrentCallId) {
        clearActiveCallSession();
        stopCallDurationCounter();
    }

    setChatCallStatusBar(callState.state, callState.incomingAlert);
    syncCallRingingState(callState);

    const shouldPromoteFromCompactOutgoing = compactOutgoingRingingCallId > 0
        && Number(callState.callId || 0) === compactOutgoingRingingCallId
        && (callState.state === 'active' || callState.state === 'muted');
    if (shouldPromoteFromCompactOutgoing) {
        compactOutgoingRingingCallId = 0;
        setCallOverlayMode('full');
    } else if (Number(callState.callId || 0) !== compactOutgoingRingingCallId && callState.state !== 'ringing') {
        compactOutgoingRingingCallId = 0;
    }

    if ((callState.state === 'active' || callState.state === 'muted') && typeof stopAllNotificationSounds === 'function') {
        stopAllNotificationSounds();
    }

    const shouldRestoreSession = Boolean(options.allowRestore)
        && !localStream
        && safeActiveCallId > 0
        && (currentUserJoined || isReconnectingCall);
    if (shouldRestoreSession) {
        await restoreCallSession(activeCall);
    }
}

async function fetchCurrentActiveCall() {
    const response = await fetch(callPath('/api/calls/current'));
    const payload = await response.json();
    return {
        call: payload?.call || null,
        incomingCall: payload?.incoming_call || null
    };
}

async function refreshGlobalCallState(options = {}) {
    if (chatCallStatusInFlight && !options.force) return;

    chatCallStatusInFlight = true;
    try {
        const snapshot = await fetchCurrentActiveCall();
        let activeCall = snapshot?.call || null;
        const incomingCall = snapshot?.incomingCall || null;
        const chatId = Number(currentChat?.id || 0);
        if (!activeCall && !currentCallId && chatId > 0 && normalizeChatType(currentChat?.type) === 'group') {
            const response = await fetch(callPath(`/api/calls/active/${chatId}`));
            const group = response.ok ? (await response.json())?.call : null;
            if (group && chatId === Number(currentChat?.id || 0) && !currentCallId) {
                activeCall = { ...group, chat_type: 'group' };
            }
        }
        if (activeCall && !currentChat) {
            ensureCurrentChatContext(activeCall);
        }

        await applyActiveCallSnapshot(activeCall, { allowRestore: true, incomingCallCandidate: incomingCall });

        if (!activeCall && !currentCallId) {
            setChatCallStatusBar(null);
            stopCallRingingAudio();
        }
    } catch {
        if (!currentCallId) {
            setChatCallStatusBar(null);
            stopCallRingingAudio();
        }
    } finally {
        chatCallStatusInFlight = false;
    }
}

async function initGlobalCallPersistence() {
    const persisted = readPersistedActiveCallSession();
    if (persisted) {
        setGlobalCallContext(persisted);
        ensureCurrentChatContext(persisted);
        // Suppress ringing for this call while we reconnect. The beacon may have
        // set left_at, causing current_user_joined to return 0 on this page load,
        // which would otherwise trigger the incoming-call ring before restoreCallSession runs.
        declinedCallId = Number(persisted.call_id || 0);
    }

    await refreshGlobalCallState({ force: true });

    if (globalCallStatusPollInterval) {
        clearInterval(globalCallStatusPollInterval);
    }
    globalCallStatusPollInterval = setInterval(() => {
        refreshGlobalCallState().catch(() => {});
    }, 3000);
}

function initCallLeaveBeacon() {
    if (callLeaveBeaconBound) return;
    callLeaveBeaconBound = true;

    const fireLeaveBeacon = () => {
        const callId = Number(currentCallId || 0);
        if (callId <= 0) return;
        const payload = new URLSearchParams({
            csrf_token: getCsrfToken(),
            call_id: String(callId)
        });
        navigator.sendBeacon(callPath('/api/calls/leave'), payload);
    };

    window.addEventListener('pagehide', fireLeaveBeacon);
    window.addEventListener('beforeunload', fireLeaveBeacon);
}

async function restoreCallSession(activeCall) {
    const safeCall = activeCall || globalCallContext;
    const safeChatId = Number(safeCall?.chat_id || 0);
    if (safeChatId <= 0 || callRestoreInFlight || localStream) return;

    callRestoreInFlight = true;
    try {
        ensureCurrentChatContext(safeCall);
        const restoredOverlayMode = readPersistedCallOverlayMode(Number(safeCall?.id || safeCall?.call_id || 0)) || 'full';
        await startVoiceCall({
            silentStart: true,
            initialOverlayMode: restoredOverlayMode,
            showJoinConnectingOverlay: true,
            joiningOverlayMode: 'reconnecting',
            reconnecting: true
        });
        setChatCallStatusBar(isMuted ? 'muted' : 'active');
    } catch {
    } finally {
        callRestoreInFlight = false;
    }
}

async function refreshChatCallStatusBar(options = {}) {
    const chat = currentChat;
    if (!chat) {
        await refreshGlobalCallState(options);
        return;
    }
    if (chatCallStatusInFlight && !options.force) return;

    chatCallStatusInFlight = true;
    try {
        const response = await fetch(callPath(`/api/calls/active/${chat.id}`));
        const payload = await response.json();
        if (currentChat !== chat) return;
        let activeCall = payload?.call || null;
        if (activeCall) {
            activeCall.chat_id = Number(activeCall?.chat_id || chat.id || 0);
            activeCall.chat_type = normalizeChatType(chat.type || 'personal');
        }

        const hasLocalOrPersistedCall = Number(currentCallId || globalCallContext?.id || 0) > 0;
        if (!activeCall && hasLocalOrPersistedCall) {
            const globalSnapshot = await fetchCurrentActiveCall().catch(() => null);
            if (currentChat !== chat) return;
            const globalActiveCall = globalSnapshot?.call || null;
            if (globalActiveCall) {
                activeCall = globalActiveCall;
            }
        }

        await applyActiveCallSnapshot(activeCall, { allowRestore: false });
    } catch {
        if (currentChat === chat && !currentCallId) {
            setChatCallStatusBar(null);
            stopCallRingingAudio();
        }
    } finally {
        chatCallStatusInFlight = false;
    }
}


async function startVoiceCall(options = {}) {
    const chatId = Number(currentChat?.id || 0);
    if (!chatId || startingVoiceCall) return;
    const chatType = normalizeChatType(currentChat?.type || 'personal');
    const restoringThisCall = options.reconnecting && !localStream && Number(globalCallContext?.chat_id || 0) === chatId;
    if (!restoringThisCall && (currentChat.user_in_active_call === true || currentUserInActiveCall)) {
        showToast(uiText('you_are_already_in_an_active_call'), 'error');
        return;
    }
    if (chatType === 'personal' && currentChat.can_start_calls === false) {
        showToast(uiText('you_can_t_call_a_banned_user'), 'error');
        return;
    }

    startingVoiceCall = true;
    let rawMicStream;
    let start;
    try {
        try {
            rawMicStream = await navigator.mediaDevices.getUserMedia(getSavedAudioConstraints());
        } catch {
            showToast(callText('microphone_unavailable'), 'error');
            return;
        }

        if (chatId !== Number(currentChat?.id || 0) || !rawMicStream.getAudioTracks().length) {
            rawMicStream.getTracks().forEach((track) => track.stop());
            return;
        }
        start = await postForm('/api/calls/start', {
            csrf_token: getCsrfToken(),
            chat_id: String(chatId)
        }).catch(() => null);
        if (!start?.call_id) {
            rawMicStream.getTracks().forEach((track) => track.stop());
            showToast(start?.error || uiText('unable_to_start_call'), 'error');
            return;
        }
    } finally {
        startingVoiceCall = false;
    }

    currentCallId = start.call_id;
    applyCallTurnTicket(start.turn ?? null);
    setChatUserInActiveCall(true);
    if (chatType === 'group') {
        stopCallDurationCounter();
    } else if (start.joined_existing) {
        startCallDurationCounter(Date.now());
    } else {
        stopCallDurationCounter();
    }
    if (typeof stopAllNotificationSounds === 'function') {
        stopAllNotificationSounds();
    }
    isCallOfferer = !start.joined_existing;
    hadCallPeerConnected = false;
    const persistedCall = {
        call_id: Number(start.call_id || 0),
        chat_id: chatId,
        chat_type: chatType,
        started_at: new Date().toISOString(),
        started_by: Number(currentUserId || 0),
        current_user_joined: 1,
        participant_count: start.joined_existing ? 2 : 1
    };
    setGlobalCallContext({
        id: persistedCall.call_id,
        chat_id: persistedCall.chat_id,
        chat_type: persistedCall.chat_type,
        started_by: persistedCall.started_by,
        current_user_joined: persistedCall.current_user_joined,
        participant_count: persistedCall.participant_count
    });
    persistActiveCallSession(persistedCall);

    if (start.joined_existing) {
        compactOutgoingRingingCallId = 0;
        stopCallRingingAudio();
        setChatCallStatusBar(isMuted ? 'muted' : 'active');
    } else {
        if (chatType === 'group') {
            compactOutgoingRingingCallId = 0;
            stopCallRingingAudio();
            setChatCallStatusBar(isMuted ? 'muted' : 'active');
        } else {
            compactOutgoingRingingCallId = Number(currentCallId || 0);
            setChatCallStatusBar('ringing');
            syncCallRingingState({ state: 'ringing', callId: Number(currentCallId || 0), ringingDirection: 'outgoing', incomingAlert: false });
        }
    }
    let processedStream;
    try {
        processedStream = setupMicGainPipeline(rawMicStream);
    } catch (e) {
        teardownMicGainPipeline();
        processedStream = rawMicStream;
    }
    localStream = new MediaStream(processedStream.getAudioTracks());
    refreshGroupMemberActionMenus();
    bindCallAudioUnlockHandlers();
    startLocalSpeakingDetection();
    const localVideo = document.getElementById('local-video');
    if (localVideo) localVideo.srcObject = localStream;
    sendLocalMediaMetaSignal();

    const screenshareWrap = document.getElementById('screenshare-btn-wrap');
    if (screenshareWrap) {
        screenshareWrap.classList.toggle('hidden', isMobileDevice());
    }
    updateVideoButton();
    updateScreenShareButton();
    updateLocalPipLayout();
    updateCallVideoTileLayout();
    callParticipantsPanelOpen = true;
    updateCallParticipantsPanelVisibility();

    const isCompactOutgoingRinging = !start.joined_existing && chatType === 'personal';
    const isJoinedExistingGroupCall = start.joined_existing && chatType === 'group';
    const defaultOverlayMode = (isCompactOutgoingRinging || isJoinedExistingGroupCall) ? 'hidden' : 'full';
    setCallOverlayMode(normalizeCallOverlayMode(options.initialOverlayMode || defaultOverlayMode));
    if (start.joined_existing && (!options.silentStart || options.showJoinConnectingOverlay)) {
        showCallConnectingOverlay({
            durationMs: 3000,
            mode: options.joiningOverlayMode || 'connecting'
        });
    }
    applySidebarStatus({
        effective_status: 'busy',
        effective_status_label: callText('busy_state'),
        effective_status_text_class: 'text-amber-400',
        effective_status_dot_class: 'bg-amber-500'
    });
    await startCallSignaling({ fast: Boolean(options.reconnecting) });
    refreshChatCallStatusBar({ force: true });
    const isNewPrivateCallStart = chatType === 'personal' && !start.joined_existing;
    if (!options.silentStart && !isNewPrivateCallStart) {
        showToast(uiText('call_started'), 'success');
    }
}

function toggleMute() {
    if (!localStream) return;
    isMuted = !isMuted;
    localStream.getAudioTracks().forEach(track => { track.enabled = !isMuted; });
    if (isMuted) {
        localParticipantSpeaking = false;
        setTileSpeaking(document.getElementById('local-media-container'), false);
        updateRemoteSpeakingIndicator(CALL_SELF_FOCUS_PEER_ID, false);
    }
    const btn = document.getElementById('mute-btn');
    if (btn) {
        btn.innerHTML = isMuted ? '<i class="fa fa-microphone-slash"></i>' : '<i class="fa fa-microphone"></i>';
        btn.classList.toggle('bg-amber-700', isMuted);
        btn.classList.toggle('border-amber-600', isMuted);
        btn.classList.toggle('bg-zinc-800', !isMuted);
        btn.classList.toggle('border-zinc-700', !isMuted);
    }
    refreshChatCallStatusBar({ force: true });
}

function isMobileDevice() {
    return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
}

function forEachCallPeerConnection(callback) {
    callPeerConnections.forEach((pc, peerId) => {
        if (!pc || pc.connectionState === 'closed') {
            return;
        }
        callback(pc, peerId);
    });
}

function getLiveLocalCameraTrack() {
    if (!localStream) return null;
    return localStream.getVideoTracks().find((track) => track.readyState === 'live') || null;
}

function getLiveLocalScreenTrack() {
    if (!screenStream) return null;
    return screenStream.getVideoTracks().find((track) => track.readyState === 'live') || null;
}

function getDesiredOutgoingVideoTracks() {
    const tracks = [];
    const cameraTrack = getLiveLocalCameraTrack();
    const screenTrack = getLiveLocalScreenTrack();

    if (isVideoEnabled && cameraTrack) {
        tracks.push({ track: cameraTrack, stream: localStream });
    }
    if (isScreenSharing && screenTrack) {
        tracks.push({ track: screenTrack, stream: screenStream });
    }

    return tracks;
}

function syncOutgoingVideoTracksAcrossPeers() {
    const desiredTracks = getDesiredOutgoingVideoTracks();
    const desiredTrackIds = new Set(desiredTracks.map((entry) => entry.track.id));

    forEachCallPeerConnection((pc) => {
        const senders = pc.getSenders().filter((sender) => sender.track && sender.track.kind === 'video');

        senders.forEach((sender) => {
            if (!desiredTrackIds.has(sender.track.id)) {
                pc.removeTrack(sender);
            }
        });

        const existingSenderTrackIds = new Set(
            pc.getSenders()
                .filter((sender) => sender.track && sender.track.kind === 'video')
                .map((sender) => sender.track.id)
        );

        desiredTracks.forEach(({ track, stream }) => {
            if (existingSenderTrackIds.has(track.id)) {
                return;
            }
            if (stream) {
                pc.addTrack(track, stream);
            }
        });
    });
}

function sendLocalMediaMetaSignal() {
    const cameraTrack = getLiveLocalCameraTrack();
    const screenTrack = getLiveLocalScreenTrack();

    sendMetaSignal({
        screen_sharing: Boolean(isScreenSharing && screenTrack),
        camera_enabled: Boolean(isVideoEnabled && cameraTrack),
        screen_track_id: screenTrack ? screenTrack.id : '',
        camera_track_id: cameraTrack ? cameraTrack.id : '',
        screen_started_at_ms: Number(localScreenShareStartedAtMs || 0),
        camera_started_at_ms: Number(localCameraStartedAtMs || 0)
    });
}

async function toggleVideoInCall() {
    const targetStream = localStream;
    if (!targetStream) return;

    if (!isVideoEnabled) {
        try {
            const cameraStream = await navigator.mediaDevices.getUserMedia(getSavedVideoConstraints());
            const videoTrack = cameraStream.getVideoTracks()[0];
            if (!videoTrack || targetStream !== localStream || isVideoEnabled) {
                cameraStream.getTracks().forEach((track) => track.stop());
                return;
            }

            targetStream.addTrack(videoTrack);
            const localVideo = document.getElementById('local-video');
            if (localVideo) localVideo.srcObject = targetStream;
            isVideoEnabled = true;
            localCameraStartedAtMs = Date.now();

            syncOutgoingVideoTracksAcrossPeers();
        } catch (e) {
            showToast(uiText('could_not_enable_camera'), 'error');
            return;
        }
    } else {
        localStream.getVideoTracks().forEach(track => { track.stop(); localStream.removeTrack(track); });
        isVideoEnabled = false;
        localCameraStartedAtMs = 0;
        syncOutgoingVideoTracksAcrossPeers();
    }

    updateVideoButton();
    updateLocalPipLayout();
    sendLocalMediaMetaSignal();
}

function updateVideoButton() {
    const btn = document.getElementById('toggle-video-btn');
    if (!btn) return;
    btn.innerHTML = isVideoEnabled ? '<i class="fa fa-video"></i>' : '<i class="fa fa-video-slash"></i>';
    btn.classList.toggle('bg-emerald-700', isVideoEnabled);
    btn.classList.toggle('border-emerald-600', isVideoEnabled);
    btn.classList.toggle('bg-zinc-800', !isVideoEnabled);
    btn.classList.toggle('border-zinc-700', !isVideoEnabled);
}

function updateScreenShareButton() {
    const btn = document.getElementById('screenshare-btn');
    const screenshareWrap = document.getElementById('screenshare-btn-wrap');
    const onMobile = isMobileDevice();
    if (screenshareWrap) {
        screenshareWrap.classList.toggle('hidden', onMobile);
    }
    if (!btn) return;
    if (onMobile) return;
    btn.classList.toggle('bg-emerald-700', isScreenSharing);
    btn.classList.toggle('border-emerald-600', isScreenSharing);
    btn.classList.toggle('bg-zinc-800', !isScreenSharing);
    btn.classList.toggle('border-zinc-700', !isScreenSharing);
}

// ── Call overlay window management ──────────────────────────────────────────

function setCallOverlayMode(mode) {
    callOverlayMode = normalizeCallOverlayMode(mode);
    const overlay = document.getElementById('call-overlay');
    const appLayout = document.getElementById('app-layout');
    if (!overlay) return;

    const half = callOverlayMode === 'half';
    overlay.classList.toggle('hidden', callOverlayMode === 'hidden');
    overlay.classList.toggle('call-overlay-half', half);
    if (appLayout) {
        appLayout.style.marginTop = half ? '50vh' : '';
        appLayout.style.height = half ? '50vh' : '';
    }

    persistCallOverlayMode(callOverlayMode);

    updateCallOverlayModeButtons();
    updateCallParticipantsPanelVisibility();
    // Refresh status bar so the "Show" hint updates based on new mode
    refreshChatCallStatusBar({ force: true });
}

function updateCallOverlayModeButtons() {
    ['hidden', 'half', 'full'].forEach(m => {
        const btn = document.getElementById(`call-overlay-${m}-btn`);
        if (!btn) return;
        const active = callOverlayMode === m;
        btn.classList.toggle('bg-zinc-600', active);
        btn.classList.toggle('border-zinc-500', active);
        btn.classList.toggle('bg-zinc-800', !active);
        btn.classList.toggle('border-zinc-700', !active);
    });
}

function toggleCallParticipantsPanel() {
    setCallParticipantsPanelOpen(!callParticipantsPanelOpen);
}

function setCallParticipantsPanelOpen(isOpen) {
    callParticipantsPanelOpen = Boolean(isOpen);
    updateCallParticipantsPanelVisibility();
}

function updateCallParticipantsPanelVisibility() {
    const panel = document.getElementById('call-participants-panel');
    const toggleButton = document.getElementById('call-participants-toggle-btn');
    if (!panel || !toggleButton) {
        return;
    }

    toggleButton.classList.remove('hidden');

    panel.classList.toggle('hidden', !callParticipantsPanelOpen);
    panel.setAttribute('aria-hidden', callParticipantsPanelOpen ? 'false' : 'true');
    toggleButton.setAttribute('aria-expanded', callParticipantsPanelOpen ? 'true' : 'false');
    toggleButton.title = callText(callParticipantsPanelOpen ? 'hide_participants' : 'show_participants');
    toggleButton.classList.toggle('bg-zinc-600', callParticipantsPanelOpen);
    toggleButton.classList.toggle('border-zinc-500', callParticipantsPanelOpen);
    toggleButton.classList.toggle('bg-zinc-800', !callParticipantsPanelOpen);
    toggleButton.classList.toggle('border-zinc-700', !callParticipantsPanelOpen);
}

function getSortedRemotePeerIds() {
    return Array.from(callPeerStates.keys())
        .map((peerId) => Number(peerId || 0))
        .filter((peerId) => peerId > 0)
        .sort((leftPeerId, rightPeerId) => {
            const leftUsername = String(callPeerStates.get(leftPeerId)?.username || callText('participant')).toLowerCase();
            const rightUsername = String(callPeerStates.get(rightPeerId)?.username || callText('participant')).toLowerCase();
            const byName = leftUsername.localeCompare(rightUsername);
            if (byName !== 0) return byName;
            return leftPeerId - rightPeerId;
        });
}

// ── Local PiP layout ─────────────────────────────────────────────────────────

function togglePipMode() {
    localPipMode = localPipMode === 'screen-main' ? 'webcam-main' : 'screen-main';
    updateLocalPipLayout();
}

function updateLocalPipLayout() {
    const container = document.getElementById('local-media-container');
    const localVideo = document.getElementById('local-video');
    const screenVideo = document.getElementById('screen-share-video');
    const pipBtn = document.getElementById('pip-toggle-btn');
    const placeholder = document.getElementById('local-video-placeholder');
    if (!container || !localVideo || !screenVideo) return;

    const isPip = isScreenSharing && isVideoEnabled;

    // Reset corner-video inline overrides
    [localVideo, screenVideo].forEach(v => {
        v.style.bottom = '';
        v.style.left = '';
        v.style.width = '';
        v.style.height = '';
        v.style.objectFit = '';
        v.style.borderRadius = '';
        v.style.border = '';
        v.style.cursor = '';
        v.style.zIndex = '';
        v.onclick = null;
        // Restore absolute fill (they are absolutely positioned in the container)
        v.style.position = 'absolute';
        v.style.inset = '0';
    });
    // Container always keeps its fixed size
    container.style.width = '320px';
    container.style.height = '180px';

    if (!isPip) {
        pipBtn?.classList.add('hidden');
        if (isScreenSharing) {
            screenVideo.classList.remove('hidden');
            localVideo.classList.add('hidden');
            if (placeholder) placeholder.classList.add('hidden');
        } else if (isVideoEnabled) {
            localVideo.classList.remove('hidden');
            screenVideo.classList.add('hidden');
            if (placeholder) placeholder.classList.add('hidden');
        } else {
            // Audio only: show mic placeholder
            localVideo.classList.add('hidden');
            screenVideo.classList.add('hidden');
            if (placeholder) placeholder.classList.remove('hidden');
        }
        return;
    }

    // PiP mode: both screen share and camera active
    pipBtn?.classList.remove('hidden');
    if (placeholder) placeholder.classList.add('hidden');

    const mainVideo = localPipMode === 'screen-main' ? screenVideo : localVideo;
    const cornerVideo = localPipMode === 'screen-main' ? localVideo : screenVideo;

    mainVideo.classList.remove('hidden');
    mainVideo.style.position = 'absolute';
    mainVideo.style.inset = '0';
    mainVideo.style.width = '100%';
    mainVideo.style.height = '100%';
    mainVideo.style.objectFit = 'contain';
    mainVideo.style.zIndex = '0';

    cornerVideo.classList.remove('hidden');
    cornerVideo.style.position = 'absolute';
    cornerVideo.style.inset = '';
    cornerVideo.style.bottom = '8px';
    cornerVideo.style.left = '8px';
    cornerVideo.style.width = '120px';
    cornerVideo.style.height = '80px';
    cornerVideo.style.objectFit = 'cover';
    cornerVideo.style.borderRadius = '8px';
    cornerVideo.style.border = '2px solid #52525b';
    cornerVideo.style.cursor = 'pointer';
    cornerVideo.style.zIndex = '1';
    cornerVideo.onclick = togglePipMode;
}

// ── Remote user username & spotlight ────────────────────────────────────────

function updateRemoteUsernameLabel() {
    const btn = document.getElementById('remote-username-btn');
    if (!btn) return;
    btn.textContent = peerUsername || callText('participant');
    btn.disabled = true;
    btn.style.cursor = 'default';
    btn.classList.remove('hover:text-white', 'hover:underline', 'underline-offset-2');
    btn.title = '';
}

function spotlightRemoteUser() {
    return;
}

function updateRemoteMediaPipLayout(state) {
    const container = document.getElementById('remote-video-container');
    const cameraVideo = document.getElementById('remote-camera-video');
    const screenVideo = document.getElementById('remote-screen-video');
    const placeholder = document.getElementById('remote-video-placeholder');
    if (!container || !cameraVideo || !screenVideo || !placeholder) return;

    const hasCamera = hasLiveVideoTrack(state?.cameraTrack || null);
    const hasScreen = hasLiveVideoTrack(state?.screenTrack || null);

    [cameraVideo, screenVideo].forEach((video) => {
        video.classList.add('hidden');
        video.style.position = 'absolute';
        video.style.inset = '0';
        video.style.width = '100%';
        video.style.height = '100%';
        video.style.objectFit = 'contain';
        video.style.bottom = '';
        video.style.left = '';
        video.style.border = '';
        video.style.borderRadius = '';
        video.style.cursor = '';
        video.style.zIndex = '';
        video.onclick = null;
    });

    if (!hasCamera && !hasScreen) {
        placeholder.classList.remove('hidden');
        return;
    }

    placeholder.classList.add('hidden');

    if (hasCamera && hasScreen) {
        const primaryType = resolvePrimaryRemoteFeedType(state);
        const mainVideo = primaryType === 'screen' ? screenVideo : cameraVideo;
        const cornerVideo = primaryType === 'screen' ? cameraVideo : screenVideo;

        mainVideo.classList.remove('hidden');
        mainVideo.style.objectFit = 'contain';
        mainVideo.style.zIndex = '0';

        cornerVideo.classList.remove('hidden');
        cornerVideo.style.inset = '';
        cornerVideo.style.bottom = '8px';
        cornerVideo.style.left = '8px';
        cornerVideo.style.width = '120px';
        cornerVideo.style.height = '80px';
        cornerVideo.style.objectFit = 'cover';
        cornerVideo.style.borderRadius = '8px';
        cornerVideo.style.border = '2px solid #52525b';
        cornerVideo.style.cursor = 'pointer';
        cornerVideo.style.zIndex = '1';
        cornerVideo.onclick = () => {
            state.preferredPrimaryType = primaryType === 'screen' ? 'camera' : 'screen';
            if (state?.isSelfFocus) {
                selfFocusPreferredPrimaryType = state.preferredPrimaryType;
            }
            updateRemoteMediaPipLayout(state);
            updateDynamicRemotePeerTiles(activeRemotePeerId);
        };
        return;
    }

    const singleVideo = hasScreen ? screenVideo : cameraVideo;
    singleVideo.classList.remove('hidden');
    singleVideo.style.objectFit = 'contain';
    singleVideo.style.zIndex = '0';
}

function updateCallVideoTileLayout() {
    const remoteTile = document.getElementById('remote-user-tile');
    const localTile = document.getElementById('local-user-tile');
    const callVideos = document.getElementById('call-videos');
    const remoteContainer = document.getElementById('remote-video-container');
    if (!remoteTile || !localTile || !callVideos) return;

    callVideos.style.position = 'relative';
    callVideos.style.display = 'block';

    remoteTile.style.width = '100%';
    remoteTile.style.height = '100%';
    remoteTile.style.display = 'flex';
    remoteTile.style.flexDirection = 'column';
    remoteTile.style.alignItems = 'stretch';
    remoteTile.style.gap = '8px';

    if (remoteContainer) {
        remoteContainer.style.flex = '1';
        remoteContainer.style.width = '100%';
        remoteContainer.style.height = '';
        remoteContainer.style.borderRadius = '12px';
    }

    localTile.style.display = 'none';
}

// ── Meta signaling (screen_sharing status) ───────────────────────────────────

async function sendMetaSignal(data) {
    const callId = Number(currentCallId || 0);
    const generation = callSignalGeneration;
    if (!callId) return;
    await postCallSignal(callId, { type: 'meta', data: JSON.stringify(data) });

    const peerIds = Array.from(callPeerConnections.keys());
    for (const peerId of peerIds) {
        if (generation !== callSignalGeneration || callId !== Number(currentCallId || 0)) return;
        await sendSignalToPeer(peerId, 'meta', data);
    }
}

// ── Screen share toggle ───────────────────────────────────────────────────────

function toggleScreenShare() {
    if (isMobileDevice()) {
        return;
    }
    if (!currentCallId) {
        showToast(uiText('start_a_call_first'), 'info');
        return;
    }
    if (isScreenSharing) {
        stopScreenShare(true);
        return;
    }
    const defaultQuality = window.CAUSETTE_CALLS?.videoQuality?.screen;
    if (defaultQuality && defaultQuality !== 'ask') {
        void startScreenShare(defaultQuality);
        return;
    }
    const remember = document.getElementById('remember-screenshare-quality');
    if (remember) remember.checked = false;
    document.getElementById('screenshare-modal')?.classList.remove('hidden');
}

function closeScreenShareModal() {
    document.getElementById('screenshare-modal')?.classList.add('hidden');
}

// ── Mic gain pipeline ─────────────────────────────────────────────────────────

function getSavedMicVolume() {
    const saved = localStorage.getItem(CALL_MIC_VOLUME_KEY);
    if (saved !== null) return parseFloat(saved);
    return 1.0;
}

function getSavedSpeakerVolume() {
    const saved = localStorage.getItem(CALL_SPEAKER_VOLUME_KEY);
    if (saved !== null) return parseFloat(saved);
    return 1.0;
}

function applyRemoteSpeakerVolume(vol) {
    remoteAudioElements.forEach(el => { el.volume = vol; });
}

function setupMicGainPipeline(rawStream) {
    teardownMicGainPipeline();
    const ctx = getOrCreateAudioContext();
    const source = ctx.createMediaStreamSource(rawStream);
    const gain = ctx.createGain();
    gain.gain.value = getSavedMicVolume();
    const dest = ctx.createMediaStreamDestination();
    source.connect(gain);
    gain.connect(dest);
    micGainNode = gain;
    micGainSource = source;
    micGainDestination = dest;
    micGainInputStream = rawStream;
    return dest.stream;
}

function teardownMicGainPipeline() {
    if (micGainInputStream) {
        micGainInputStream.getTracks().forEach((track) => {
            try { track.stop(); } catch (e) {}
        });
        micGainInputStream = null;
    }
    if (micGainSource) { try { micGainSource.disconnect(); } catch(e) {} micGainSource = null; }
    if (micGainNode) { try { micGainNode.disconnect(); } catch(e) {} micGainNode = null; }
    micGainDestination = null;
}

function startSettingsLevelMeter() {
    stopSettingsLevelMeter();
    if (!localStream || !localStream.getAudioTracks().length) return;

    const ctx = getOrCreateAudioContext();
    const source = ctx.createMediaStreamSource(localStream);
    const analyser = ctx.createAnalyser();
    analyser.fftSize = 256;
    analyser.smoothingTimeConstant = 0.5;
    source.connect(analyser);
    settingsLevelAnalyser = { source, analyser };

    const data = new Uint8Array(analyser.fftSize);
    const bar = document.getElementById('call-settings-level');

    function tick() {
        settingsLevelRaf = requestAnimationFrame(tick);
        analyser.getByteTimeDomainData(data);
        let sum = 0;
        for (let i = 0; i < data.length; i++) {
            const s = (data[i] - 128) / 128;
            sum += s * s;
        }
        const rms = Math.sqrt(sum / data.length);
        const pct = Math.min(100, rms * 400);
        if (bar) bar.style.width = pct + '%';
    }
    tick();
}

function stopSettingsLevelMeter() {
    if (settingsLevelRaf) { cancelAnimationFrame(settingsLevelRaf); settingsLevelRaf = null; }
    if (settingsLevelAnalyser) {
        try { settingsLevelAnalyser.source.disconnect(); } catch(e) {}
        settingsLevelAnalyser = null;
    }
    const bar = document.getElementById('call-settings-level');
    if (bar) bar.style.width = '0%';
}

// ── Call settings modal ─────────────────────────────────────────────────────

function getSavedAudioConstraints() {
    const savedMicId = localStorage.getItem(CALL_PREFERRED_MIC_KEY);
    const audio = savedMicId ? { deviceId: { ideal: savedMicId } } : {};
    if (navigator.mediaDevices.getSupportedConstraints?.().noiseSuppression) {
        audio.noiseSuppression = localStorage.getItem(CALL_NOISE_SUPPRESSION_KEY) === '1';
    }
    return { audio, video: false };
}

function getVideoQualityConstraints(quality) {
    switch (quality) {
        case 'eco':
            return { width: { ideal: 1280, max: 1280 }, height: { ideal: 720, max: 720 }, frameRate: { ideal: 25, max: 25 } };
        case '1080p-30fps':
            return { width: { ideal: 1920, max: 1920 }, height: { ideal: 1080, max: 1080 }, frameRate: { ideal: 30, max: 30 } };
        case 'native-60fps':
            return { frameRate: { ideal: 60, max: 60 } };
        default:
            return {};
    }
}

function getSavedVideoConstraints(exactDeviceId = '') {
    const quality = currentCameraQuality ?? window.CAUSETTE_CALLS?.videoQuality?.camera;
    const video = getVideoQualityConstraints(quality);
    const savedCameraId = localStorage.getItem(CALL_PREFERRED_CAMERA_KEY);
    if (exactDeviceId) video.deviceId = { exact: exactDeviceId };
    else if (savedCameraId) video.deviceId = { ideal: savedCameraId };
    return { video: Object.keys(video).length ? video : true };
}

async function rememberVideoQuality(media, quality) {
    try {
        const result = await postForm('/settings/call-video', { csrf_token: getCsrfToken(), media, quality });
        if (result?.success === true && result.quality === quality) {
            const config = window.CAUSETTE_CALLS ??= {};
            (config.videoQuality ??= {})[media] = quality;
            showToast(uiText('call_video_quality_saved'), 'success');
            return;
        }
    } catch {
        // The choice still applies to the current capture.
    }
    showToast(uiText('call_video_quality_save_failed'), 'error');
}

function bindCameraQualitySettings() {
    const form = document.getElementById('call-camera-quality-form');
    const select = document.getElementById('call-camera-quality');
    const remember = document.getElementById('remember-camera-quality');
    const submit = form?.querySelector('button[type="submit"]');
    if (!select || !remember || !submit) return;

    select.value = currentCameraQuality ?? window.CAUSETTE_CALLS?.videoQuality?.camera ?? 'auto';
    remember.checked = false;
    form.onsubmit = async (event) => {
        event.preventDefault();
        if (submit.disabled) return;
        const quality = select.value;
        const persist = remember.checked;
        const callId = currentCallId;
        const camera = getLiveLocalCameraTrack();
        submit.disabled = true;
        try {
            if (camera) {
                const constraints = camera.getConstraints();
                delete constraints.width;
                delete constraints.height;
                delete constraints.frameRate;
                await camera.applyConstraints({ ...constraints, ...getVideoQualityConstraints(quality) });
            }
            if (currentCallId === callId) currentCameraQuality = quality;
            if (persist) await rememberVideoQuality('camera', quality);
            else if (currentCallId === callId) showToast(uiText('call_video_quality_applied'), 'success');
        } catch {
            showToast(uiText('call_video_quality_apply_failed'), 'error');
        } finally {
            submit.disabled = false;
        }
    };
}

function openCallSettingsModal() {
    const modal = document.getElementById('call-settings-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    populateCallSettingsDevices();
    bindCameraQualitySettings();
    const noise = document.getElementById('call-noise-suppression');
    if (noise) {
        noise.disabled = !navigator.mediaDevices?.getSupportedConstraints?.().noiseSuppression;
        noise.checked = localStorage.getItem(CALL_NOISE_SUPPRESSION_KEY) === '1';
        noise.onchange = async () => {
            const requested = noise.checked;
            const track = micGainInputStream?.getAudioTracks()[0] ?? getLiveLocalAudioTrack();
            try {
                if (track) await track.applyConstraints({ ...track.getConstraints(), noiseSuppression: requested });
                localStorage.setItem(CALL_NOISE_SUPPRESSION_KEY, requested ? '1' : '0');
            } catch {
                noise.checked = !requested;
                showToast(uiText('call_noise_suppression_failed'), 'error');
            }
        };
    }

    const volumeSlider = document.getElementById('call-settings-volume');
    if (volumeSlider) {
        volumeSlider.value = Math.round(getSavedMicVolume() * 100);
        volumeSlider.oninput = function() {
            const vol = this.value / 100;
            localStorage.setItem(CALL_MIC_VOLUME_KEY, String(vol));
            if (micGainNode) micGainNode.gain.value = vol;
        };
    }
    const speakerSlider = document.getElementById('call-settings-speaker-volume');
    if (speakerSlider) {
        speakerSlider.value = Math.round(getSavedSpeakerVolume() * 100);
        speakerSlider.oninput = function() {
            const vol = this.value / 100;
            localStorage.setItem(CALL_SPEAKER_VOLUME_KEY, String(vol));
            applyRemoteSpeakerVolume(vol);
        };
    }
    startSettingsLevelMeter();
}

function closeCallSettingsModal() {
    stopSettingsLevelMeter();
    document.getElementById('call-settings-modal')?.classList.add('hidden');
}

async function populateCallSettingsDevices() {
    let devices;
    try {
        devices = await navigator.mediaDevices.enumerateDevices();
    } catch (e) {
        showToast(uiText('could_not_list_media_devices'), 'error');
        return;
    }

    const mics = devices.filter(d => d.kind === 'audioinput');
    const cameras = devices.filter(d => d.kind === 'videoinput');

    const savedMicId = localStorage.getItem(CALL_PREFERRED_MIC_KEY) || '';
    const savedCameraId = localStorage.getItem(CALL_PREFERRED_CAMERA_KEY) || '';

    // Determine currently active device IDs from the live stream
    let activeMicId = '';
    let activeCameraId = '';
    if (localStream) {
        const audioTrack = localStream.getAudioTracks().find(t => t.readyState === 'live');
        if (audioTrack) activeMicId = audioTrack.getSettings().deviceId || '';
        const videoTrack = localStream.getVideoTracks().find(t => t.readyState === 'live');
        if (videoTrack) activeCameraId = videoTrack.getSettings().deviceId || '';
    }

    const micSelect = document.getElementById('call-settings-mic');
    if (micSelect) {
        micSelect.innerHTML = '';
        if (mics.length === 0) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = callText('no_microphones');
            micSelect.appendChild(option);
            micSelect.disabled = true;
        } else {
            mics.forEach((mic, i) => {
                const opt = document.createElement('option');
                opt.value = mic.deviceId;
                opt.textContent = mic.label || callText('microphone_number', { number: i + 1 });
                // Prefer active device, fall back to saved preference
                if (activeMicId && mic.deviceId === activeMicId) opt.selected = true;
                else if (!activeMicId && mic.deviceId === savedMicId) opt.selected = true;
                micSelect.appendChild(opt);
            });
            micSelect.disabled = (mics.length <= 1);
        }
        micSelect.onchange = handleMicChange;
    }

    const cameraWrap = document.getElementById('call-settings-camera-wrap');
    const cameraSelect = document.getElementById('call-settings-camera');
    if (cameraWrap && cameraSelect) {
        if (isVideoEnabled) {
            cameraWrap.classList.remove('hidden');
            cameraSelect.innerHTML = '';
            if (cameras.length === 0) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = callText('no_cameras');
            cameraSelect.appendChild(option);
                cameraSelect.disabled = true;
            } else {
                cameras.forEach((cam, i) => {
                    const opt = document.createElement('option');
                    opt.value = cam.deviceId;
                opt.textContent = cam.label || callText('camera_number', { number: i + 1 });
                    if (activeCameraId && cam.deviceId === activeCameraId) opt.selected = true;
                    else if (!activeCameraId && cam.deviceId === savedCameraId) opt.selected = true;
                    cameraSelect.appendChild(opt);
                });
                cameraSelect.disabled = (cameras.length <= 1);
            }
            cameraSelect.onchange = handleCameraChange;
        } else {
            cameraWrap.classList.add('hidden');
        }
    }
}

async function handleMicChange() {
    const micSelect = document.getElementById('call-settings-mic');
    if (!micSelect) return;
    const deviceId = micSelect.value;
    if (!deviceId) return;

    localStorage.setItem(CALL_PREFERRED_MIC_KEY, deviceId);

    const targetStream = localStream;
    if (!targetStream) return;

    let rawStream = null;
    let pipelineConfigured = false;
    try {
        rawStream = await navigator.mediaDevices.getUserMedia({
            audio: { ...getSavedAudioConstraints().audio, deviceId: { exact: deviceId } },
            video: false
        });
        if (targetStream !== localStream || micSelect.value !== deviceId || !rawStream.getAudioTracks().length) {
            rawStream.getTracks().forEach((track) => track.stop());
            return;
        }
        const processedStream = setupMicGainPipeline(rawStream);
        pipelineConfigured = true;
        const newAudioTrack = processedStream.getAudioTracks()[0];
        if (!newAudioTrack) return;

        localStream.getAudioTracks().forEach(track => {
            track.stop();
            localStream.removeTrack(track);
        });

        localStream.addTrack(newAudioTrack);
        newAudioTrack.enabled = !isMuted;

        forEachCallPeerConnection((pc) => {
            ensureOutgoingAudioTrackOnPeerConnection(pc);
        });

        startLocalSpeakingDetection();

        const modal = document.getElementById('call-settings-modal');
        if (modal && !modal.classList.contains('hidden')) {
            startSettingsLevelMeter();
        }
    } catch (e) {
        if (rawStream && !pipelineConfigured) {
            rawStream.getTracks().forEach((track) => {
                try { track.stop(); } catch (stopError) {}
            });
        }
        showToast(uiText('could_not_switch_microphone'), 'error');
    }
}

async function handleCameraChange() {
    const cameraSelect = document.getElementById('call-settings-camera');
    if (!cameraSelect) return;
    const deviceId = cameraSelect.value;
    if (!deviceId) return;

    localStorage.setItem(CALL_PREFERRED_CAMERA_KEY, deviceId);

    const targetStream = localStream;
    if (!targetStream || !isVideoEnabled) return;

    try {
        const newStream = await navigator.mediaDevices.getUserMedia(getSavedVideoConstraints(deviceId));
        const newVideoTrack = newStream.getVideoTracks()[0];
        if (!newVideoTrack || targetStream !== localStream || cameraSelect.value !== deviceId || !isVideoEnabled) {
            newStream.getTracks().forEach((track) => track.stop());
            return;
        }

        localStream.getVideoTracks().forEach(track => {
            if (screenStream && screenStream.getVideoTracks().some(st => st.id === track.id)) {
                return;
            }
            track.stop();
            localStream.removeTrack(track);
        });

        localStream.addTrack(newVideoTrack);

        const localVideo = document.getElementById('local-video');
        if (localVideo) localVideo.srcObject = localStream;

        syncOutgoingVideoTracksAcrossPeers();
    } catch (e) {
        showToast(uiText('could_not_switch_camera'), 'error');
    }
}

navigator.mediaDevices?.addEventListener?.('devicechange', () => {
    const modal = document.getElementById('call-settings-modal');
    if (modal && !modal.classList.contains('hidden')) {
        populateCallSettingsDevices();
    }
});

async function startScreenShare(quality, remember = false) {
    const callId = Number(currentCallId || 0);
    if (isMobileDevice() || !callId || screenShareRequest || screenStream) return;
    closeScreenShareModal();
    const request = {};
    screenShareRequest = request;

    const constraints = getVideoQualityConstraints(quality);
    const videoConstraints = Object.keys(constraints).length ? constraints : true;

    let capture;
    try {
        capture = await navigator.mediaDevices.getDisplayMedia({ video: videoConstraints, audio: false });
        if (screenShareRequest !== request || Number(currentCallId || 0) !== callId || screenStream) {
            capture.getTracks().forEach((track) => track.stop());
            return;
        }
    } catch (e) {
        if (screenShareRequest === request && e.name !== 'NotAllowedError') {
            showToast(uiText('could_not_start_screen_share'), 'error');
        }
        return;
    } finally {
        if (screenShareRequest === request) {
            screenShareRequest = null;
        }
    }

    const screenTrack = capture.getVideoTracks()[0];
    if (!screenTrack) {
        capture.getTracks().forEach((track) => track.stop());
        showToast(uiText('no_screen_selected'), 'error');
        return;
    }

    screenStream = capture;
    const screenVideo = document.getElementById('screen-share-video');
    if (screenVideo) {
        screenVideo.srcObject = screenStream;
    }

    isScreenSharing = true;
    localScreenShareStartedAtMs = Date.now();
    syncOutgoingVideoTracksAcrossPeers();
    updateScreenShareButton();
    updateLocalPipLayout();
    sendLocalMediaMetaSignal();

    screenTrack.onended = () => {
        if (screenStream === capture) stopScreenShare(true);
    };
    if (remember) void rememberVideoQuality('screen', quality);
}

async function stopScreenShare(restoreCamera = true) {
    if (screenStream) {
        screenStream.getTracks().forEach(track => track.stop());
        screenStream = null;
    }
    isScreenSharing = false;
    localScreenShareStartedAtMs = 0;

    const screenVideo = document.getElementById('screen-share-video');
    if (screenVideo) {
        screenVideo.srcObject = null;
    }

    const targetStream = localStream;
    if (restoreCamera && isVideoEnabled && targetStream && !getLiveLocalCameraTrack()) {
        try {
            const cameraStream = await navigator.mediaDevices.getUserMedia(getSavedVideoConstraints());
            const cameraTrack = cameraStream.getVideoTracks()[0];
            if (targetStream !== localStream) {
                cameraStream.getTracks().forEach((track) => track.stop());
                return;
            }
            if (!cameraTrack || !isVideoEnabled) {
                cameraStream.getTracks().forEach((track) => track.stop());
            } else {
                targetStream.getVideoTracks().forEach((track) => {
                    track.stop();
                    targetStream.removeTrack(track);
                });
                targetStream.addTrack(cameraTrack);
                const localVideo = document.getElementById('local-video');
                if (localVideo) localVideo.srcObject = targetStream;
                localCameraStartedAtMs = Date.now();
            }
        } catch (e) {}
    }

    syncOutgoingVideoTracksAcrossPeers();
    updateScreenShareButton();
    updateLocalPipLayout();
    sendLocalMediaMetaSignal();
}

async function endCall() {
    if (currentCallId) {
        await postForm('/api/calls/end', { csrf_token: getCsrfToken(), call_id: String(currentCallId) }).catch(() => {});
    }
    await cleanupLocalCallSession({ restorePresence: true });
}

function setupPeerConnection() {
    return null;
}

function shouldInitiatePeerOffer(peerId, connection = null) {
    const me = Number(currentUserId || 0);
    const other = Number(peerId || 0);
    if (!(me > 0 && other > 0) || me === other) {
        return false;
    }
    return Boolean(connection?.remoteDescription) || me < other;
}

function getLiveLocalAudioTrack() {
    if (!localStream) return null;
    return localStream.getAudioTracks().find((track) => track.readyState === 'live') || null;
}

function ensureOutgoingAudioTrackOnPeerConnection(pc) {
    if (!pc || !localStream) return;

    const audioTrack = getLiveLocalAudioTrack();
    if (!audioTrack) return;

    const audioSenders = pc.getSenders().filter((sender) => sender.track && sender.track.kind === 'audio');
    if (audioSenders.length === 0) {
        pc.addTrack(audioTrack, localStream);
        return;
    }

    audioSenders.forEach((sender) => {
        if (!sender.track || sender.track.id === audioTrack.id) {
            return;
        }
        sender.replaceTrack(audioTrack).catch(() => {});
    });
}

function parseSignalPayload(rawPayload) {
    try {
        return JSON.parse(String(rawPayload || ''));
    } catch (e) {
        return null;
    }
}

function ensureRemoteAudioElement(peerId) {
    let audioElement = remoteAudioElements.get(peerId);
    if (audioElement) {
        return audioElement;
    }

    audioElement = document.createElement('audio');
    audioElement.autoplay = true;
    audioElement.playsInline = true;
    audioElement.controls = false;
    audioElement.muted = false;
    audioElement.volume = getSavedSpeakerVolume();
    audioElement.dataset.peerId = String(peerId);
    audioElement.className = 'fixed w-px h-px opacity-0 pointer-events-none -z-10';
    document.body.appendChild(audioElement);
    remoteAudioElements.set(peerId, audioElement);
    return audioElement;
}

function requestRemoteAudioPlayback(peerId = 0) {
    if (!remoteAudioElements.size) return;

    if (peerId) {
        const audioElement = remoteAudioElements.get(Number(peerId));
        audioElement?.play?.().catch(() => {});
        return;
    }

    remoteAudioElements.forEach((audioElement) => {
        audioElement?.play?.().catch(() => {});
    });
}

function bindCallAudioUnlockHandlers() {
    if (document.body.dataset.callAudioUnlockBound === '1') {
        return;
    }
    document.body.dataset.callAudioUnlockBound = '1';

    const unlockPlayback = () => {
        requestRemoteAudioPlayback();
        if (speakingAudioCtx && speakingAudioCtx.state === 'suspended') {
            speakingAudioCtx.resume().catch(() => {});
        }
    };

    const listenerOptions = { passive: true };
    ['pointerdown', 'touchstart', 'keydown'].forEach((eventName) => {
        window.addEventListener(eventName, unlockPlayback, listenerOptions);
    });
}

function getOrCreatePeerState(peerId) {
    if (!callPeerStates.has(peerId)) {
        callPeerStates.set(peerId, {
            remoteStream: new MediaStream(),
            remoteCameraStream: new MediaStream(),
            remoteScreenStream: new MediaStream(),
            cameraTrackId: '',
            screenTrackId: '',
            cameraStartedAtMs: 0,
            screenStartedAtMs: 0,
            preferredPrimaryType: '',
            cameraTrack: null,
            screenTrack: null,
            pendingIce: [],
            username: '',
            screenSharing: false,
            cameraEnabled: false,
            makingOffer: false,
            isApplyingRemote: false,
        });
    }
    return callPeerStates.get(peerId);
}

function hasLiveVideoTrack(track) {
    return Boolean(track && track.kind === 'video' && track.readyState === 'live');
}

function resolvePrimaryRemoteFeedType(state) {
    if (!state) return 'camera';

    const hasCamera = hasLiveVideoTrack(state.cameraTrack);
    const hasScreen = hasLiveVideoTrack(state.screenTrack);

    if (!hasCamera && !hasScreen) return 'camera';
    if (hasCamera && !hasScreen) return 'camera';
    if (!hasCamera && hasScreen) return 'screen';

    if (state.preferredPrimaryType === 'camera' || state.preferredPrimaryType === 'screen') {
        return state.preferredPrimaryType;
    }

    const cameraStartedAtMs = Number(state.cameraStartedAtMs || 0);
    const screenStartedAtMs = Number(state.screenStartedAtMs || 0);
    if (cameraStartedAtMs > 0 && screenStartedAtMs > 0) {
        return cameraStartedAtMs <= screenStartedAtMs ? 'camera' : 'screen';
    }

    return 'camera';
}

function getPreferredParticipantStream(state) {
    if (!state) return null;

    const primaryType = resolvePrimaryRemoteFeedType(state);
    if (primaryType === 'screen' && state.remoteScreenStream.getVideoTracks().length > 0) {
        return state.remoteScreenStream;
    }
    if (primaryType === 'camera' && state.remoteCameraStream.getVideoTracks().length > 0) {
        return state.remoteCameraStream;
    }
    if (state.remoteScreenStream.getVideoTracks().length > 0) {
        return state.remoteScreenStream;
    }
    if (state.remoteCameraStream.getVideoTracks().length > 0) {
        return state.remoteCameraStream;
    }
    return state.remoteStream;
}

function setPeerVideoTrackForPurpose(state, purpose, track) {
    if (!state || !track || track.kind !== 'video') return;

    const isScreen = purpose === 'screen';
    const trackKey = isScreen ? 'screenTrack' : 'cameraTrack';
    const streamKey = isScreen ? 'remoteScreenStream' : 'remoteCameraStream';

    state[trackKey] = track;
    const stream = state[streamKey];
    if (!stream) return;

    stream.getVideoTracks().forEach((existingTrack) => {
        if (existingTrack.id !== track.id) {
            stream.removeTrack(existingTrack);
        }
    });

    if (!stream.getVideoTracks().some((existingTrack) => existingTrack.id === track.id)) {
        stream.addTrack(track);
    }
}

function clearEndedPeerVideoTrack(state, purpose, trackId) {
    if (!state) return;

    const isScreen = purpose === 'screen';
    const trackKey = isScreen ? 'screenTrack' : 'cameraTrack';
    const streamKey = isScreen ? 'remoteScreenStream' : 'remoteCameraStream';
    const currentTrack = state[trackKey];
    if (!currentTrack || currentTrack.id !== trackId) return;

    state[streamKey].getVideoTracks().forEach((existingTrack) => {
        if (existingTrack.id === trackId) {
            state[streamKey].removeTrack(existingTrack);
        }
    });
    state[trackKey] = null;
}

function applyPeerMediaMeta(state, payload) {
    if (!state || !payload || typeof payload !== 'object') return;

    if (Object.prototype.hasOwnProperty.call(payload, 'screen_sharing')) {
        state.screenSharing = Boolean(payload.screen_sharing);
    }
    if (Object.prototype.hasOwnProperty.call(payload, 'camera_enabled')) {
        state.cameraEnabled = Boolean(payload.camera_enabled);
    }

    if (Object.prototype.hasOwnProperty.call(payload, 'screen_track_id')) {
        state.screenTrackId = String(payload.screen_track_id || '');
    }
    if (Object.prototype.hasOwnProperty.call(payload, 'camera_track_id')) {
        state.cameraTrackId = String(payload.camera_track_id || '');
    }

    if (Object.prototype.hasOwnProperty.call(payload, 'screen_started_at_ms')) {
        state.screenStartedAtMs = Math.max(0, Number(payload.screen_started_at_ms || 0));
    }
    if (Object.prototype.hasOwnProperty.call(payload, 'camera_started_at_ms')) {
        state.cameraStartedAtMs = Math.max(0, Number(payload.camera_started_at_ms || 0));
    }
}

function assignIncomingVideoTrack(state, track) {
    if (!state || !track || track.kind !== 'video') return;

    const trackId = String(track.id || '');
    let purpose = 'camera';

    if (trackId && state.screenTrackId && trackId === state.screenTrackId) {
        purpose = 'screen';
    } else if (trackId && state.cameraTrackId && trackId === state.cameraTrackId) {
        purpose = 'camera';
    } else if (state.screenSharing && !hasLiveVideoTrack(state.screenTrack)) {
        purpose = 'screen';
    } else if (!hasLiveVideoTrack(state.cameraTrack)) {
        purpose = 'camera';
    } else if (state.screenSharing) {
        purpose = 'screen';
    }

    setPeerVideoTrackForPurpose(state, purpose, track);

    const expectedTrackId = purpose === 'screen' ? state.screenTrackId : state.cameraTrackId;
    if (!expectedTrackId) {
        if (purpose === 'screen') {
            state.screenTrackId = trackId;
        } else {
            state.cameraTrackId = trackId;
        }
    }

    track.onended = () => {
        clearEndedPeerVideoTrack(state, purpose, trackId);
        refreshActiveRemoteTile();
    };
}

function toggleCallSelfView() {
    hideCallSelfView = !hideCallSelfView;
    document.getElementById('toggle-call-self-view')?.setAttribute('aria-pressed', String(hideCallSelfView));
    if (hideCallSelfView && activeRemotePeerId === CALL_SELF_FOCUS_PEER_ID) activeRemotePeerId = 0;
    refreshActiveRemoteTile();
}

function updateDynamicRemotePeerTiles(primaryPeerId = 0) {
    const participantsList = document.getElementById('call-participants-list');
    if (!participantsList) {
        return;
    }

    const sortedRemotePeerIds = getSortedRemotePeerIds();
    const participants = [
        ...(hideCallSelfView ? [] : [{
            peerId: CALL_SELF_FOCUS_PEER_ID,
            username: localUsername || callText('you'),
            isSelf: true,
            stream: (isScreenSharing && screenStream) ? screenStream : localStream,
            screenSharing: Boolean(isScreenSharing)
        }]),
        ...sortedRemotePeerIds.map((peerId) => {
            const state = callPeerStates.get(peerId);
            return {
                peerId,
                username: String(state?.username || callText('participant')),
                isSelf: false,
                stream: getPreferredParticipantStream(state),
                screenSharing: Boolean(state?.screenSharing)
            };
        })
    ];

    const renderSignature = participants
        .map((participant) => {
            const liveVideoTrackIds = participant.stream
                && typeof participant.stream.getVideoTracks === 'function'
                ? participant.stream
                    .getVideoTracks()
                    .filter((track) => track.readyState === 'live')
                    .map((track) => String(track.id || ''))
                    .sort()
                    .join(',')
                : '';

            return [
                Number(participant.peerId || 0),
                participant.username,
                participant.isSelf ? '1' : '0',
                participant.screenSharing ? '1' : '0',
                liveVideoTrackIds
            ].join('|');
        })
        .join('||');

    if (callParticipantsRenderSignature === renderSignature) {
        participants.forEach((participant) => {
            const tile = participantsList.querySelector(`.js-call-participant-tile[data-peer-id="${Number(participant.peerId || 0)}"]`);
            if (!tile) {
                return;
            }
            const isSelected = Number(activeRemotePeerId || 0) === participant.peerId;
            const isSpeaking = isParticipantSpeaking(participant.peerId);
            applyParticipantTileVisualState(tile, { isSelected, isSpeaking });
        });
        updateCallParticipantsPanelVisibility();
        return;
    }

    callParticipantsRenderSignature = renderSignature;

    participantsList.replaceChildren();

    participants.forEach((participant) => {
        const tile = document.createElement('div');
        tile.className = 'js-call-participant-tile shrink-0 flex flex-col items-stretch gap-1.5 rounded-xl border border-zinc-700 bg-zinc-900/70 p-2 w-36 md:w-full';
        tile.dataset.peerId = String(participant.peerId);

        const videoContainer = document.createElement('div');
        videoContainer.className = 'js-call-participant-video-container relative rounded-xl overflow-hidden bg-zinc-900 border border-zinc-700 flex items-center justify-center';
        videoContainer.dataset.peerId = String(participant.peerId);
        videoContainer.style.width = '100%';
        videoContainer.style.aspectRatio = '16 / 9';

        const video = document.createElement('video');
        video.autoplay = true;
        video.playsInline = true;
        if (participant.isSelf) {
            video.muted = true;
        }
        video.className = 'hidden absolute inset-0 w-full h-full object-contain';

        const placeholder = document.createElement('div');
        placeholder.className = 'js-call-participant-placeholder absolute inset-0 flex items-center justify-center';
        placeholder.innerHTML = '<i class="fa fa-user text-4xl text-zinc-700"></i>';

        const liveVideoStream = participant.stream
            && typeof participant.stream.getVideoTracks === 'function'
            && participant.stream.getVideoTracks().some((track) => track.readyState === 'live')
            ? participant.stream
            : null;

        if (liveVideoStream) {
            video.srcObject = liveVideoStream;
            video.classList.remove('hidden');
            placeholder.classList.add('hidden');
            video.play().catch(() => {});
        }

        videoContainer.appendChild(video);
        videoContainer.appendChild(placeholder);

        const nameButton = document.createElement('button');
        nameButton.type = 'button';
        nameButton.className = 'js-call-participant-username text-xs text-zinc-300 text-left truncate';
        nameButton.textContent = participant.isSelf ? callText('self_name', { name: participant.username }) : participant.username;
        const hasLiveVideo = Boolean(liveVideoStream);

        const selectAsPrimary = () => {
            if (Number(activeRemotePeerId || 0) === participant.peerId) {
                return;
            }
            activeRemotePeerId = participant.peerId;
            remoteSpotlighted = false;
            refreshActiveRemoteTile();
        };

        videoContainer.classList.add('cursor-pointer');
        nameButton.classList.add('hover:text-zinc-100', 'hover:underline', 'underline-offset-2');
        videoContainer.onclick = selectAsPrimary;
        nameButton.onclick = selectAsPrimary;

        const nameRow = document.createElement('div');
        nameRow.className = 'flex items-center gap-1.5';
        nameRow.appendChild(nameButton);

        const statusIcon = document.createElement('span');
        statusIcon.className = 'text-[11px] text-zinc-300 shrink-0 flex items-center gap-1';
        const statusIcons = [];

        if (hasLiveVideo) {
            statusIcons.push(`<i class="fa fa-video" title="${escapeHtml(uiText('video_calling'))}"></i>`);
        }
        if (participant.screenSharing) {
            statusIcons.push(`<i class="fa fa-display" title="${escapeHtml(uiText('screen_sharing'))}"></i>`);
        }

        if (statusIcons.length > 0) {
            statusIcon.innerHTML = statusIcons.join('');
            nameRow.appendChild(statusIcon);
        }

        const isSelected = Number(activeRemotePeerId || 0) === participant.peerId;
        const isSpeaking = isParticipantSpeaking(participant.peerId);
        applyParticipantTileVisualState(tile, { isSelected, isSpeaking });

        tile.appendChild(videoContainer);
        tile.appendChild(nameRow);
        participantsList.appendChild(tile);
    });

    updateCallParticipantsPanelVisibility();
}

function refreshActiveRemoteTile() {
    const remoteCameraVideo = document.getElementById('remote-camera-video');
    const remoteScreenVideo = document.getElementById('remote-screen-video');
    const remotePlaceholder = document.getElementById('remote-video-placeholder');
    const sortedRemotePeerIds = getSortedRemotePeerIds();

    const isSelfFocused = Number(activeRemotePeerId || 0) === CALL_SELF_FOCUS_PEER_ID;

    if (!isSelfFocused && (!activeRemotePeerId || !callPeerStates.has(activeRemotePeerId))) {
        activeRemotePeerId = sortedRemotePeerIds[0] || 0;
    }

    const state = activeRemotePeerId > 0 ? callPeerStates.get(activeRemotePeerId) : null;
    peerConnection = activeRemotePeerId > 0 ? (callPeerConnections.get(activeRemotePeerId) || null) : null;

    if (isSelfFocused && remoteCameraVideo && remoteScreenVideo) {
        peerUsername = localUsername ? callText('self_name', { name: localUsername }) : callText('you');
        remoteIsScreenSharing = Boolean(isScreenSharing);
        remoteCameraVideo.muted = true;
        remoteScreenVideo.muted = true;

        if (remoteCameraVideo.srcObject !== localStream) {
            remoteCameraVideo.srcObject = localStream;
        }
        if (remoteScreenVideo.srcObject !== screenStream) {
            remoteScreenVideo.srcObject = screenStream;
        }

        const localCameraTrack = localStream?.getVideoTracks?.().find((track) => track.readyState === 'live') || null;
        const localScreenTrack = screenStream?.getVideoTracks?.().find((track) => track.readyState === 'live') || null;

        const hasCameraVideo = hasLiveVideoTrack(localCameraTrack);
        const hasScreenVideo = Boolean(isScreenSharing) && hasLiveVideoTrack(localScreenTrack);
        remoteHasVideo = hasCameraVideo || hasScreenVideo;

        const preferredSelfPrimaryType =
            selfFocusPreferredPrimaryType === 'camera' || selfFocusPreferredPrimaryType === 'screen'
                ? selfFocusPreferredPrimaryType
                : (hasScreenVideo ? 'screen' : 'camera');

        const selfFocusState = {
            cameraTrack: localCameraTrack,
            screenTrack: localScreenTrack,
            preferredPrimaryType: preferredSelfPrimaryType,
            cameraStartedAtMs: 0,
            screenStartedAtMs: 0,
            isSelfFocus: true
        };

        updateRemoteMediaPipLayout(selfFocusState);
        selfFocusPreferredPrimaryType = selfFocusState.preferredPrimaryType;

        if (hasCameraVideo) {
            remoteCameraVideo.play().catch(() => {});
        }
        if (hasScreenVideo) {
            remoteScreenVideo.play().catch(() => {});
        }

        remotePlaceholder?.classList.toggle('hidden', remoteHasVideo);
        updateCallVideoTileLayout();
        updateDynamicRemotePeerTiles(activeRemotePeerId);
        updateRemoteUsernameLabel();
        setTileSpeaking(document.getElementById('remote-video-container'), false);
        updateCallParticipantsPanelVisibility();
        return;
    }

    if (!state || !remoteCameraVideo || !remoteScreenVideo) {
        remoteHasVideo = false;
        remoteIsScreenSharing = false;
        if (remoteCameraVideo) {
            remoteCameraVideo.srcObject = null;
            remoteCameraVideo.classList.add('hidden');
        }
        if (remoteScreenVideo) {
            remoteScreenVideo.srcObject = null;
            remoteScreenVideo.classList.add('hidden');
        }
        remotePlaceholder?.classList.remove('hidden');
        updateCallVideoTileLayout();
        updateDynamicRemotePeerTiles(0);
        peerUsername = '';
        updateRemoteUsernameLabel();
        updateCallParticipantsPanelVisibility();
        return;
    }

    peerUsername = state.username || callText('participant');
    remoteIsScreenSharing = Boolean(state.screenSharing);
    remoteCameraVideo.muted = false;
    remoteScreenVideo.muted = false;

    if (remoteCameraVideo.srcObject !== state.remoteCameraStream) {
        remoteCameraVideo.srcObject = state.remoteCameraStream;
    }
    if (remoteScreenVideo.srcObject !== state.remoteScreenStream) {
        remoteScreenVideo.srcObject = state.remoteScreenStream;
    }

    const hasCameraVideo = hasLiveVideoTrack(state.cameraTrack);
    const hasScreenVideo = hasLiveVideoTrack(state.screenTrack);
    const hasVideo = hasCameraVideo || hasScreenVideo;
    remoteHasVideo = hasVideo;
    updateRemoteMediaPipLayout(state);
    if (hasCameraVideo) {
        remoteCameraVideo.play().catch(() => {});
    }
    if (hasScreenVideo) {
        remoteScreenVideo.play().catch(() => {});
    }
    updateCallVideoTileLayout();
    updateDynamicRemotePeerTiles(activeRemotePeerId);
    updateRemoteUsernameLabel();
    const _activeSpeaking = activeRemotePeerId ? remoteAnalysers.get(activeRemotePeerId)?.speaking : false;
    setTileSpeaking(document.getElementById('remote-video-container'), Boolean(_activeSpeaking));
    updateCallParticipantsPanelVisibility();
}

function removePeerConnection(peerId) {
    const existing = callPeerConnections.get(peerId);
    if (existing) {
        try { existing.close(); } catch (e) {}
    }
    callPeerConnections.delete(peerId);
    callPeerStates.delete(peerId);

    stopRemoteSpeakingDetection(peerId);

    const audioEl = remoteAudioElements.get(peerId);
    if (audioEl?.parentNode) {
        audioEl.parentNode.removeChild(audioEl);
    }
    remoteAudioElements.delete(peerId);

    const extraTile = document.querySelector(`.js-call-participant-tile[data-peer-id="${Number(peerId || 0)}"]`);
    if (extraTile) {
        extraTile.remove();
    }

    if (activeRemotePeerId === peerId) {
        activeRemotePeerId = 0;
    }
    refreshActiveRemoteTile();
}

async function postCallSignal(callId, fields, stillConnected = () => true) {
    const generation = callSignalGeneration;
    const body = { csrf_token: getCsrfToken(), call_id: String(callId), ...fields };
    for (let attempt = 0; attempt < 3; attempt += 1) {
        if (generation !== callSignalGeneration || callId !== Number(currentCallId || 0) || !stillConnected()) return;

        const result = await postForm('/api/calls/signal', body).catch(() => null);
        const retryDelay = Number(result?.retry_after_ms || 0);
        if (result?.success || !Number.isFinite(retryDelay) || retryDelay <= 0 || attempt === 2) return;
        const delay = Math.min(retryDelay, 200) + Math.random() * 60;
        await new Promise((resolve) => setTimeout(resolve, delay));
    }
}

async function sendSignalToPeer(peerId, type, payload, connection = null) {
    if (!currentCallId || !peerId) return;
    await postCallSignal(Number(currentCallId), {
        to_user_id: String(peerId),
        type,
        data: JSON.stringify(payload)
    }, () => connection === null || callPeerConnections.get(peerId) === connection);
}

async function flushPendingIce(peerId) {
    const state = callPeerStates.get(peerId);
    const pc = callPeerConnections.get(peerId);
    if (!state || !pc || !pc.remoteDescription) {
        return;
    }

    const queue = [...state.pendingIce];
    state.pendingIce = [];
    for (const candidate of queue) {
        try {
            await pc.addIceCandidate(new RTCIceCandidate(candidate));
        } catch (e) {}
    }
}

function ensurePeerConnection(peerId, username = '') {
    const numericPeerId = Number(peerId || 0);
    if (!numericPeerId) return null;

    const existing = callPeerConnections.get(numericPeerId);
    if (existing) {
        const existingState = getOrCreatePeerState(numericPeerId);
        if (username) existingState.username = username;
        ensureOutgoingAudioTrackOnPeerConnection(existing);
        return existing;
    }

    const peerState = getOrCreatePeerState(numericPeerId);
    if (username) peerState.username = username;

    const pc = new RTCPeerConnection({
        iceServers: currentCallIceServers()
    });

    if (localStream) {
        localStream.getTracks().forEach((track) => pc.addTrack(track, localStream));
    }
    ensureOutgoingAudioTrackOnPeerConnection(pc);

    pc.ontrack = (event) => {
        const stream = (event.streams && event.streams[0]) ? event.streams[0] : null;
        if (stream && stream !== peerState.remoteStream && stream.getAudioTracks().length > 0) {
            peerState.remoteStream = stream;
        } else if (event.track && event.track.kind === 'audio' && !peerState.remoteStream.getTracks().includes(event.track)) {
            peerState.remoteStream.addTrack(event.track);
        }

        if (event.track.kind === 'audio') {
            const audioEl = ensureRemoteAudioElement(numericPeerId);
            if (audioEl.srcObject !== peerState.remoteStream) {
                audioEl.srcObject = peerState.remoteStream;
            }
            requestRemoteAudioPlayback(numericPeerId);
            startRemoteSpeakingDetection(numericPeerId);
        }

        if (event.track.kind === 'video') {
            assignIncomingVideoTrack(peerState, event.track);
            if (!activeRemotePeerId) {
                activeRemotePeerId = numericPeerId;
            }
        }
        refreshActiveRemoteTile();
    };

    pc.onicecandidate = async (event) => {
        if (!event.candidate || !currentCallId) return;
        await sendSignalToPeer(numericPeerId, 'ice', event.candidate, pc);
    };

    pc.onnegotiationneeded = async () => {
        if (!currentCallId || !shouldInitiatePeerOffer(numericPeerId, pc)) return;
        if (pc.signalingState !== 'stable' || peerState.makingOffer || peerState.isApplyingRemote) return;
        try {
            peerState.makingOffer = true;
            const offer = await pc.createOffer();
            await pc.setLocalDescription(offer);
            await sendSignalToPeer(numericPeerId, 'offer', offer, pc);
        } catch (e) {
        } finally {
            peerState.makingOffer = false;
        }
    };

    pc.onconnectionstatechange = () => {
        const state = pc.connectionState;
        if (state === 'failed' || state === 'closed') {
            removePeerConnection(numericPeerId);
            return;
        }
        if (state === 'connected') {
            const allConnected = callPeerConnections.size > 0 &&
                Array.from(callPeerConnections.values()).every(p => p.connectionState === 'connected');
            if (allConnected) rampDownCallSignalPolling();
        }
        if (state === 'disconnected') {
            setTimeout(() => {
                if (pc.connectionState === 'disconnected') {
                    removePeerConnection(numericPeerId);
                }
            }, 2000);
        }
    };

    callPeerConnections.set(numericPeerId, pc);
    if (!activeRemotePeerId) {
        activeRemotePeerId = numericPeerId;
    }
    refreshActiveRemoteTile();
    return pc;
}

function syncPeerParticipants(participants) {
    const remoteParticipants = Array.isArray(participants) ? participants : [];
    const activePeerIds = new Set();

    remoteParticipants.forEach((participant) => {
        const peerId = Number(participant?.user_id || 0);
        if (!peerId) return;
        activePeerIds.add(peerId);

        ensurePeerConnection(peerId, String(participant?.username || callText('participant')));
        const state = getOrCreatePeerState(peerId);
        state.username = String(participant?.username || state.username || callText('participant'));
        applyPeerMediaMeta(state, {
            screen_sharing: Boolean(participant?.screen_sharing)
        });
    });

    Array.from(callPeerConnections.keys()).forEach((peerId) => {
        if (!activePeerIds.has(peerId)) {
            removePeerConnection(peerId);
        }
    });

    hadCallPeerConnected = hadCallPeerConnected || remoteParticipants.length > 0;

    // Sync any active screenshare/camera tracks onto peer connections that were
    // just created (e.g. a reconnecting peer). ensurePeerConnection only adds audio;
    // video tracks must be re-applied whenever a new connection is established.
    syncOutgoingVideoTracksAcrossPeers();

    refreshActiveRemoteTile();
}

async function handleIncomingCallSignal(signal) {
    const fromUserId = Number(signal?.from_user_id || 0);
    const signalType = String(signal?.type || '');
    const payload = parseSignalPayload(signal?.payload);
    if (!fromUserId || !signalType || !payload) {
        return;
    }

    const pc = ensurePeerConnection(fromUserId);
    if (!pc) return;
    const state = getOrCreatePeerState(fromUserId);

    if (signalType === 'offer') {
        const collision = state.makingOffer || pc.signalingState !== 'stable';
        state.ignoredOffer = collision && shouldInitiatePeerOffer(fromUserId);
        if (state.ignoredOffer) return;
        try {
            state.isApplyingRemote = true;
            if (pc.signalingState === 'have-local-offer') {
                await pc.setLocalDescription({ type: 'rollback' });
            }
            await pc.setRemoteDescription(new RTCSessionDescription(payload));
            await flushPendingIce(fromUserId);
            const answer = await pc.createAnswer();
            await pc.setLocalDescription(answer);
            state.isApplyingRemote = false;
            await sendSignalToPeer(fromUserId, 'answer', answer, pc);
        } catch (e) {
        } finally {
            state.isApplyingRemote = false;
        }
        return;
    }

    if (signalType === 'answer') {
        try {
            if (pc.signalingState === 'have-local-offer') {
                await pc.setRemoteDescription(new RTCSessionDescription(payload));
                state.ignoredOffer = false;
                await flushPendingIce(fromUserId);
            }
        } catch (e) {}
        return;
    }

    if (signalType === 'ice') {
        if (state.ignoredOffer) return;
        if (pc.remoteDescription) {
            try {
                await pc.addIceCandidate(new RTCIceCandidate(payload));
            } catch (e) {}
        } else {
            state.pendingIce.push(payload);
        }
        return;
    }

    if (signalType === 'meta') {
        applyPeerMediaMeta(state, payload);
        refreshActiveRemoteTile();
    }
}

function rampDownCallSignalPolling(generation = callSignalGeneration) {
    if (!callSignalPollFastMode || generation !== callSignalGeneration) return;
    callSignalPollFastMode = false;
    if (callSignalPollFastModeTimeout) {
        clearTimeout(callSignalPollFastModeTimeout);
        callSignalPollFastModeTimeout = null;
    }
    if (callSignalPollInterval) {
        clearInterval(callSignalPollInterval);
        callSignalPollInterval = null;
    }
    if (currentCallId) {
        callSignalPollInterval = setInterval(pollCallSignal, 1200);
    }
}

function stopCallSignalPolling() {
    callSignalGeneration += 1;
    callSignalRequest?.abort();
    callSignalRequest = null;
    if (callSignalPollInterval) {
        clearInterval(callSignalPollInterval);
        callSignalPollInterval = null;
    }
    if (callSignalPollFastModeTimeout) {
        clearTimeout(callSignalPollFastModeTimeout);
        callSignalPollFastModeTimeout = null;
    }
    callSignalPollFastMode = false;
}

async function startCallSignaling(options = {}) {
    stopCallSignalPolling();
    const generation = callSignalGeneration;
    const callId = Number(currentCallId || 0);
    if (!callId) return;

    const persistedSession = readPersistedActiveCallSession();
    const persistedCursor = Number(persistedSession?.signal_cursor || 0);
    const persistedCallId = Number(persistedSession?.call_id || 0);
    callSignalCursor = (persistedCursor > 0 && persistedCallId === callId)
        ? persistedCursor
        : 0;

    callSignalPollFastMode = Boolean(options.fast);
    const pollInterval = callSignalPollFastMode ? 300 : 1200;

    await pollCallSignal();
    if (generation !== callSignalGeneration || callId !== Number(currentCallId || 0)) return;

    callSignalPollInterval = setInterval(pollCallSignal, pollInterval);

    if (callSignalPollFastMode) {
        callSignalPollFastModeTimeout = setTimeout(() => rampDownCallSignalPolling(generation), 15000);
    }
}

async function pollCallSignal() {
    const callId = Number(currentCallId || 0);
    if (!callId || callSignalRequest) return;

    const request = new AbortController();
    const isCurrent = () => callSignalRequest === request
        && callId === Number(currentCallId || 0)
        && !request.signal.aborted;
    callSignalRequest = request;
    const timeout = setTimeout(() => request.abort(), 5000);
    try {
        let renewal = '';
        if (Date.now() >= callTurnRefreshAt) {
            renewal = '&refresh_ice=1';
            callTurnRefreshAt = Date.now() + 15000;
        }
        const response = await fetch(callPath(`/api/calls/signal/${callId}?since_id=${callSignalCursor}${renewal}`), {
            signal: request.signal,
        });
        if (!response.ok || !isCurrent()) return;

        const data = await response.json();
        if (!data || data.error || !isCurrent()) return;

        if (Object.hasOwn(data, 'turn')) {
            applyCallTurnTicket(data.turn);
        }
        syncPeerParticipants(data.participants || []);
        for (const signal of Array.isArray(data.signals) ? data.signals : []) {
            if (!isCurrent()) return;
            await handleIncomingCallSignal(signal);
        }

        if (isCurrent() && Number.isSafeInteger(Number(data.next_since_id))) {
            callSignalCursor = Math.max(callSignalCursor, Number(data.next_since_id || 0));
            try {
                const raw = sessionStorage.getItem(CALL_SESSION_STORAGE_KEY);
                if (raw) {
                    const parsed = JSON.parse(raw);
                    if (Number(parsed.call_id) === callId) {
                        parsed.signal_cursor = callSignalCursor;
                        sessionStorage.setItem(CALL_SESSION_STORAGE_KEY, JSON.stringify(parsed));
                    }
                }
            } catch {}
        }
    } catch {
        // The next poll retries from the last successfully processed cursor.
    } finally {
        clearTimeout(timeout);
        if (callSignalRequest === request) {
            callSignalRequest = null;
        }
    }
}

async function acceptCall() {
    // Suppress the incoming ring immediately (before the async join API call returns),
    // so a poll firing during that window can't restart the audio.
    declinedCallId = lastIncomingCallAlertId;
    stopCallRingingAudio();

    declinedCallId = 0;
    ensureCurrentChatContext(globalCallContext);
    await startVoiceCall();
}

async function joinCall() {
    const joinId = Number(latestChatCallId || lastIncomingCallAlertId || declinedCallId || 0);
    if (!joinId) {
        showToast(uiText('no_active_call_to_join'), 'info');
        return;
    }

    declinedCallId = 0;
    lastIncomingCallAlertId = joinId;
    stopCallRingingAudio();

    ensureCurrentChatContext(globalCallContext);
    await startVoiceCall();
}

async function declineCall() {
    const declinedId = Number(lastIncomingCallAlertId || currentCallId || 0);
    if (declinedId <= 0) {
        return;
    }

    const declineResult = await declineIncomingCallById(declinedId);
    const declinedCallEnded = Boolean(declineResult.ended);

    document.getElementById('accept-call-btn')?.classList.add('hidden');
    document.getElementById('decline-call-btn')?.classList.add('hidden');

    if (declinedCallEnded) {
        document.getElementById('join-call-btn')?.classList.add('hidden');
        lastIncomingCallAlertId = 0;
        latestChatCallId = 0;
    } else {
        document.getElementById('join-call-btn')?.classList.remove('hidden');
    }

    refreshGlobalCallState({ force: true }).catch(() => {});
}

// ── Speaking detection ────────────────────────────────────────────────────────

const SPEAKING_THRESHOLD = 8;   // RMS on 0-255 scale
const SPEAKING_ONSET_MS  = 80;  // must exceed threshold for this long before "speaking"
const SPEAKING_DECAY_MS  = 500; // hold "speaking" this long after audio drops

function getOrCreateAudioContext() {
    if (!speakingAudioCtx || speakingAudioCtx.state === 'closed') {
        speakingAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
    }
    if (speakingAudioCtx.state === 'suspended') {
        speakingAudioCtx.resume().catch(() => {});
    }
    return speakingAudioCtx;
}

function setTileSpeaking(container, speaking) {
    if (!container) return;
    container.classList.toggle('border-emerald-400', Boolean(speaking));
}

function isParticipantSpeaking(peerId) {
    if (Number(peerId) === CALL_SELF_FOCUS_PEER_ID) {
        return Boolean(localParticipantSpeaking);
    }

    return Boolean(remoteAnalysers.get(Number(peerId || 0))?.speaking);
}

function applyParticipantTileVisualState(tile, { isSelected = false, isSpeaking = false } = {}) {
    if (!tile) return;

    const selected = Boolean(isSelected);
    const speaking = Boolean(isSpeaking);
    tile.style.order = speaking ? '-1' : '0';

    tile.classList.toggle('bg-blue-500/10', selected);
    tile.classList.remove('border-zinc-700', 'border-blue-500', 'border-emerald-400');

    if (speaking) {
        tile.classList.add('border-emerald-400');
        return;
    }

    if (selected) {
        tile.classList.add('border-blue-500');
        return;
    }

    tile.classList.add('border-zinc-700');
}

function makeSpeakingAnalyser(stream, onSpeakingChange) {
    const ctx = getOrCreateAudioContext();
    const source = ctx.createMediaStreamSource(stream);
    const analyser = ctx.createAnalyser();
    analyser.fftSize = 512;
    analyser.smoothingTimeConstant = 0.4;
    source.connect(analyser);

    const data = new Uint8Array(analyser.fftSize);
    let onsetAt = 0;
    let decayAt  = 0;
    let speaking = false;
    let rafId;

    function tick() {
        rafId = requestAnimationFrame(tick);
        analyser.getByteTimeDomainData(data);
        let sum = 0;
        for (let i = 0; i < data.length; i++) {
            const s = (data[i] - 128) / 128;
            sum += s * s;
        }
        const rms = Math.sqrt(sum / data.length) * 255;
        const now = performance.now();
        const active = rms > SPEAKING_THRESHOLD;

        if (active) {
            decayAt = now + SPEAKING_DECAY_MS;
            if (!speaking) {
                if (!onsetAt) onsetAt = now;
                if (now - onsetAt >= SPEAKING_ONSET_MS) {
                    speaking = true;
                    onSpeakingChange(true);
                }
            }
        } else {
            onsetAt = 0;
            if (speaking && now >= decayAt) {
                speaking = false;
                onSpeakingChange(false);
            }
        }
    }

    tick();
    return { stop() { cancelAnimationFrame(rafId); }, get speaking() { return speaking; } };
}

function startLocalSpeakingDetection() {
    stopLocalSpeakingDetection();
    if (!localStream || !localStream.getAudioTracks().length) return;

    const handle = makeSpeakingAnalyser(localStream, (speaking) => {
        const isSpeaking = !isMuted && Boolean(speaking);
        localParticipantSpeaking = isSpeaking;
        setTileSpeaking(document.getElementById('local-media-container'), isSpeaking);
        updateRemoteSpeakingIndicator(CALL_SELF_FOCUS_PEER_ID, isSpeaking);
    });
    localSpeakingRaf = handle;
}

function stopLocalSpeakingDetection() {
    if (localSpeakingRaf) {
        localSpeakingRaf.stop();
        localSpeakingRaf = null;
    }
    localParticipantSpeaking = false;
    setTileSpeaking(document.getElementById('local-media-container'), false);
    updateRemoteSpeakingIndicator(CALL_SELF_FOCUS_PEER_ID, false);
}

function startRemoteSpeakingDetection(peerId) {
    const numericPeerId = Number(peerId || 0);
    if (!numericPeerId) return;
    stopRemoteSpeakingDetection(numericPeerId);

    const state = callPeerStates.get(numericPeerId);
    if (!state || !state.remoteStream || !state.remoteStream.getAudioTracks().length) return;

    const handle = makeSpeakingAnalyser(state.remoteStream, (speaking) => {
        const entry = remoteAnalysers.get(numericPeerId);
        if (entry) entry.speaking = speaking;
        updateRemoteSpeakingIndicator(numericPeerId, speaking);
    });
    remoteAnalysers.set(numericPeerId, { handle, speaking: false });
}

function stopRemoteSpeakingDetection(peerId) {
    const numericPeerId = Number(peerId || 0);
    const entry = remoteAnalysers.get(numericPeerId);
    if (!entry) return;
    entry.handle.stop();
    remoteAnalysers.delete(numericPeerId);
    updateRemoteSpeakingIndicator(numericPeerId, false);
}

function stopAllRemoteSpeakingDetection() {
    remoteAnalysers.forEach((entry, peerId) => {
        entry.handle.stop();
        updateRemoteSpeakingIndicator(peerId, false);
    });
    remoteAnalysers.clear();
}

function updateRemoteSpeakingIndicator(peerId, speaking) {
    const numericPeerId = Number(peerId || 0);
    if (numericPeerId === Number(activeRemotePeerId || 0)) {
        setTileSpeaking(document.getElementById('remote-video-container'), speaking);
    }
    const tile = document.querySelector(`.js-call-participant-tile[data-peer-id="${numericPeerId}"]`);
    if (tile) {
        applyParticipantTileVisualState(tile, {
            isSelected: Number(activeRemotePeerId || 0) === numericPeerId,
            isSpeaking: Boolean(speaking)
        });
    }
}
