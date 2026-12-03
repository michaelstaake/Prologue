function bindThreadDialog() {
    const dialog = document.getElementById('message-thread');
    if (!dialog) return;
    const root = dialog.querySelector('[data-thread-root]');
    const history = dialog.querySelector('.message-thread-history');
    const replies = dialog.querySelector('[data-thread-replies]');
    const older = dialog.querySelector('[data-thread-older]');
    const follow = dialog.querySelector('[data-thread-follow]');
    const status = dialog.querySelector('[data-thread-status]');
    const form = dialog.querySelector('[data-thread-form]');
    const input = form.elements.content;
    const submit = form.querySelector('button[type="submit"]');
    const picker = form.querySelector('[data-thread-attachment-picker]');
    const pendingFiles = form.querySelector('[data-thread-pending-attachments]');
    const renderedReplies = new WeakMap();
    let current = null;

    function responseNode(message, tag) {
        const container = document.createElement(tag);
        const header = document.createElement('header');
        const author = document.createElement('strong');
        author.textContent = message.author;
        const date = document.createElement('time');
        date.textContent = formatCompactMessageTimestamp(message.created_at);
        const content = document.createElement('p');
        content.textContent = decodeStoredMentionsToPlainText(message.content);
        header.append(author, date);
        container.append(header, content);
        return container;
    }

    function renderReplyAttachments(reply) {
        const files = document.createElement('div');
        for (const raw of reply.attachments || []) {
            const file = normalizeAttachment(raw);
            if (!file) continue;
            const card = document.createElement('div');
            card.className = 'message-thread-attachment';
            files.append(card);
            if (file.is_deleted) {
                card.textContent = file.original_name + ' · ' + uiText(file.delete_reason === 'expired' ? 'attachment_expired' : 'attachment_deleted');
                continue;
            }
            const url = new URL(file.url, location.href);
            const prefix = new URL(appPath('/a/'), location.href).pathname;
            if (url.origin !== location.origin || !url.pathname.startsWith(prefix)
                || !/^\d{16}\/\d{16}\.[a-z0-9]+$/.test(url.pathname.slice(prefix.length))) continue;
            const link = document.createElement('a');
            link.textContent = file.original_name;
            const download = new URL(url);
            download.searchParams.set('download', '1');
            link.href = download.href;
            card.append(link);
            if (['image/jpeg', 'image/png', 'image/webp'].includes(file.mime_type)) {
                const image = document.createElement('img');
                image.alt = file.original_name;
                image.loading = 'lazy';
                image.decoding = 'async';
                image.src = url.href;
                card.append(image);
            } else if (['video/mp4', 'video/webm', 'video/matroska'].includes(file.mime_type)) {
                const video = document.createElement('video');
                video.controls = true;
                video.preload = 'none';
                video.src = url.href;
                video.setAttribute('aria-label', file.original_name);
                card.append(video);
            }
        }
        return files;
    }

    function renderReplyReactions(reply) {
        const wrapper = document.createElement('div');
        const toolbar = document.createElement('div');
        toolbar.className = 'message-thread-reactions';
        const palette = document.createElement('div');
        palette.className = 'hidden';
        const select = code => {
            palette.classList.add('hidden');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.focus();
            const selected = (reply.reactions || []).some(item => item.reaction_code === code && item.reacted_by_current_user);
            changeReplyReaction(reply, selected ? '' : code);
        };
        for (const reaction of reply.reactions || []) {
            const code = normalizeReactionCode(reaction.reaction_code);
            if (!code || reaction.count <= 0) continue;
            const badge = document.createElement('button');
            badge.type = 'button';
            badge.setAttribute('aria-pressed', String(reaction.reacted_by_current_user === true));
            const label = MESSAGE_REACTION_LABEL_BY_CODE.get(code) || uiText('emoji_catalog_fallback', {code});
            badge.setAttribute('aria-label', label + ' ' + reaction.count);
            const icon = document.createElement('img');
            icon.src = getReactionImageUrlByCode(code);
            icon.alt = '';
            badge.append(icon, ' ' + reaction.count);
            badge.addEventListener('click', () => select(code));
            toolbar.append(badge);
        }
        const trigger = replyButton('react', () => {
            const opening = palette.classList.contains('hidden');
            trigger.setAttribute('aria-expanded', String(opening));
            if (opening) {
                showReactionPalette(palette, reply.id, 'thread', select);
                palette.querySelector('input')?.focus();
            } else {
                palette.classList.add('hidden');
            }
        }, 'react');
        trigger.setAttribute('aria-expanded', 'false');
        toolbar.append(trigger);
        wrapper.append(toolbar, palette);
        return wrapper;
    }

    async function changeReplyReaction(reply, code) {
        const state = current;
        if (!state || state.blocked || state.reacting.has(reply.id)) return;
        state.reacting.add(reply.id);
        state.mutationVersion += 1;
        try {
            const result = await postForm(`/api/threads/${state.id}/replies/${reply.id}/reaction`, {
                csrf_token: getCsrfToken(), reaction_code: code,
            }, {timeoutMs: 15000});
            if (current !== state) return;
            state.mutationVersion += 1;
            const entry = replies.querySelector(`[data-thread-reply="${Number(reply.id)}"]`);
            if (!Array.isArray(result?.reactions)) {
                status.textContent = uiActionError(result?.error, 'unable_to_update_reaction');
            } else if (entry && !entry.dataset.replyEditing) {
                const currentReply = renderedReplies.get(entry);
                addReply({...currentReply, reactions: result.reactions}, true);
            }
        } catch {
            if (current === state) status.textContent = uiText('unable_to_update_reaction');
        } finally {
            state.reacting.delete(reply.id);
        }
    }

    function addReply(reply, replace = false) {
        const id = Number(reply.id);
        if (!Number.isSafeInteger(id) || id <= 0) return;
        const existing = replies.querySelector(`[data-thread-reply="${id}"]`);
        if (existing) {
            if (replace) updateReply(existing, reply);
            return existing;
        }
        const entry = renderReplyText(reply);
        entry.dataset.threadReply = String(id);
        renderedReplies.set(entry, reply);
        entry.append(renderReplyAttachments(reply), renderReplyReactions(reply), renderReplyActions(entry, reply));
        const next = Array.from(replies.children).find(node => Number(node.dataset.threadReply) > id);
        replies.insertBefore(entry, next ?? null);
        return entry;
    }

    function renderReplyText(reply) {
        const entry = responseNode(reply, 'li');
        if (reply.edited_at) {
            entry.children[0].children[1].append(' ', uiText('edited'));
        }
        return entry;
    }

    function renderReplyActions(entry, reply) {
        const actions = document.createElement('div');
        actions.className = 'message-thread-reply-actions';
        if (reply.can_edit) {
            actions.append(replyButton('edit', () => editReply(entry, renderedReplies.get(entry)), 'edit'));
        }
        if (reply.can_delete) actions.append(replyButton('delete', () => confirmReplyDeletion(entry, reply.id), 'delete'));
        return actions;
    }

    function updateReply(entry, reply) {
        const previous = renderedReplies.get(entry);
        const [header, text, files, reactions, actions] = entry.children;
        renderedReplies.set(entry, reply);
        if (['author', 'created_at', 'edited_at', 'content'].some(field => previous[field] !== reply[field])) {
            const [newHeader, newText] = renderReplyText(reply).children;
            header.replaceWith(newHeader);
            text.replaceWith(newText);
        }
        if (JSON.stringify(previous.attachments) !== JSON.stringify(reply.attachments)) {
            files.replaceWith(renderReplyAttachments(reply));
        }
        const focusedAction = entry.contains(document.activeElement) && document.activeElement?.dataset.replyAction;
        if (JSON.stringify(previous.reactions) !== JSON.stringify(reply.reactions)) {
            reactions.replaceWith(renderReplyReactions(reply));
        }
        if (previous.can_edit !== reply.can_edit || previous.can_delete !== reply.can_delete) {
            actions.replaceWith(renderReplyActions(entry, reply));
        }
        if (focusedAction && !entry.contains(document.activeElement)) {
            entry.querySelector(`[data-reply-action="${focusedAction}"]`)?.focus();
        }
    }

    function replyButton(label, action, name) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = uiText(label);
        if (name) button.dataset.replyAction = name;
        button.addEventListener('click', action);
        return button;
    }

    function manageReply(entry, action, label) {
        const actions = entry.querySelector('.message-thread-reply-actions');
        if (entry.dataset.replyEditing || !actions) return null;
        entry.dataset.replyEditing = 'true';
        actions.hidden = true;
        const editor = document.createElement('form');
        editor.className = 'message-thread-edit-form';
        editor.setAttribute('aria-label', uiText(label));
        const cancel = replyButton('cancel', () => {
            editor.remove();
            delete entry.dataset.replyEditing;
            actions.hidden = false;
            actions.querySelector(`[data-reply-action="${action}"]`)?.focus();
        });
        editor.append(cancel);
        entry.append(editor);
        return editor;
    }

    function editReply(entry, reply) {
        const editor = manageReply(entry, 'edit', 'thread_edit_label');
        if (!editor) return;
        const field = document.createElement('textarea');
        field.rows = 2;
        field.maxLength = 4096;
        field.value = reply.content;
        field.required = !reply.attachments?.length;
        field.setAttribute('aria-label', uiText('thread_edit_label'));
        editor.prepend(field);
        bindReplyMutation(editor, entry, reply.id, 'edit', 'save', () => ({content: field.value.trim()}));
        field.focus();
    }

    function confirmReplyDeletion(entry, id) {
        const editor = manageReply(entry, 'delete', 'thread_delete_confirm');
        if (!editor) return;
        const prompt = document.createElement('p');
        prompt.textContent = uiText('thread_delete_confirm');
        editor.prepend(prompt);
        bindReplyMutation(editor, entry, id, 'delete', 'delete', () => ({}));
        editor.querySelector('button').focus();
    }

    function bindReplyMutation(editor, entry, id, operation, label, fields) {
        const action = document.createElement('button');
        action.type = 'submit';
        action.textContent = uiText(label);
        editor.append(action);
        editor.addEventListener('submit', async event => {
            event.preventDefault();
            const state = current;
            if (!state || state.blocked || action.disabled) return;
            const failure = operation === 'edit' ? 'failed_to_edit_message' : 'failed_to_delete_message';
            const values = fields();
            status.textContent = '';
            const controls = Array.from(editor.elements);
            controls.forEach(control => { control.disabled = true; });
            try {
                const result = await postForm(`/api/threads/${state.id}/replies/${id}/${operation}`, {
                    csrf_token: getCsrfToken(), ...values,
                }, {timeoutMs: 15000});
                if (current !== state || !entry.isConnected) return;
                if (operation === 'edit' && Number(result?.reply?.id) === Number(id)) {
                    state.mutationVersion += 1;
                    editor.remove();
                    delete entry.dataset.replyEditing;
                    entry.querySelector('.message-thread-reply-actions').hidden = false;
                    addReply(result.reply, true)?.querySelector('[data-reply-action="edit"]')?.focus();
                } else if (operation === 'delete' && result?.deleted === true) {
                    state.mutationVersion += 1;
                    entry.remove();
                    (form.hidden ? history : input).focus();
                } else {
                    status.textContent = uiActionError(result?.error, failure);
                }
            } catch {
                if (current === state) status.textContent = uiText(failure);
            } finally {
                controls.forEach(control => { control.disabled = false; });
            }
        });
    }

    function refreshBatch(state) {
        const entries = Array.from(replies.children);
        if (!entries.length) return [];
        const start = state.refreshOffset >= entries.length ? 0 : state.refreshOffset;
        const batch = entries.slice(start, start + 40);
        state.refreshOffset = start + batch.length;
        return batch.filter(entry => !entry.dataset.replyEditing);
    }

    function refreshReplies(data, previous) {
        if (!Array.isArray(data.refreshed)) return;
        const present = new Set(data.refreshed.map(reply => String(reply.id)));
        for (const entry of previous) {
            if (!entry.dataset.replyEditing && !present.has(entry.dataset.threadReply)) entry.remove();
        }
        for (const reply of data.refreshed) {
            const entry = replies.querySelector(`[data-thread-reply="${Number(reply.id)}"]`);
            if (!entry?.dataset.replyEditing) addReply(reply, true);
        }
    }

    function reset() {
        if (!current) return;
        clearInterval(current.timer);
        current.request?.abort();
        current.upload?.abort();
        current = null;
        delete dialog.dataset.loadedThreadId;
    }

    function renderPendingFiles(state) {
        if (!pendingFiles || !picker) return;
        const busy = Boolean(state.upload || state.sending || state.removing);
        const items = state.files.map(file => {
            const item = document.createElement('li');
            item.textContent = file.original_name;
            const remove = replyButton('delete_pending_attachment', () => removePendingFile(state, file.id));
            remove.disabled = busy;
            item.append(remove);
            return item;
        });
        pendingFiles.replaceChildren(...items);
        pendingFiles.hidden = items.length === 0;
        picker.disabled = busy || !picker.accept;
        submit.disabled = busy;
    }

    async function removePendingFile(state, id) {
        if (current !== state || state.upload || state.sending || state.removing) return;
        state.removing = true;
        renderPendingFiles(state);
        try {
            const result = await postForm('/api/attachments/delete', {
                csrf_token: getCsrfToken(), attachment_id: String(id), pending_only: '1',
            }, {timeoutMs: 15000});
            if (current !== state) return;
            if (!result?.success && result?.error !== 'attachment_unavailable') {
                status.textContent = uiActionError(result?.error, 'attachment_upload_failed');
                return;
            }
            state.files = state.files.filter(file => file.id !== id);
            status.textContent = '';
        } catch {
            if (current === state) status.textContent = uiText('attachment_upload_failed');
        } finally {
            state.removing = false;
            if (current === state) renderPendingFiles(state);
        }
    }

    picker?.addEventListener('change', async () => {
        const state = current;
        const files = Array.from(picker.files || []);
        picker.value = '';
        if (!state || state.blocked || form.hidden || state.upload || state.sending || state.removing || !files.length) return;
        if (state.files.length + files.length > Number(picker.dataset.maxCount)) {
            status.textContent = uiText('attachment_batch_too_large');
            return;
        }
        if (!filesMatchAcceptedExtensions(files, picker.accept)) {
            status.textContent = uiText('attachment_invalid_type');
            return;
        }
        const request = new AbortController();
        state.upload = request;
        renderPendingFiles(state);
        let failure = '';
        try {
            for (const file of files) {
                if (current !== state || request.signal.aborted) break;
                const data = new FormData();
                data.append('csrf_token', getCsrfToken());
                data.append('chat_id', String(state.chatId));
                data.append('thread_root_id', String(state.id));
                data.append('attachment', file);
                status.textContent = uiText('attachment_uploading');
                const uploaded = await uploadMultipart('/api/attachments/upload', data, (_ratio, processing) => {
                    if (current === state && processing) status.textContent = uiText('attachment_processing');
                }, request.signal);
                if (current !== state || state.blocked) break;
                const payload = JSON.parse(uploaded.text);
                const attachment = normalizeAttachment(payload?.attachment);
                if (uploaded.status < 200 || uploaded.status >= 300 || !payload?.success || !attachment) {
                    failure = uiActionError(payload?.error, uploaded.status === 413 ? 'attachment_too_large' : 'attachment_upload_failed');
                    break;
                }
                state.files.push(attachment);
                renderPendingFiles(state);
            }
        } catch {
            failure = uiText('attachment_upload_failed');
        } finally {
            state.upload = null;
            if (current === state && !state.blocked) {
                status.textContent = failure;
                renderPendingFiles(state);
            }
        }
    });

    async function load(state, direction) {
        if (state.request || state.blocked) return;
        const request = new AbortController();
        const followVersion = state.followVersion;
        const mutationVersion = state.mutationVersion;
        const refresh = direction === 'later' ? refreshBatch(state) : [];
        state.request = request;
        const query = new URLSearchParams();
        if (direction === 'initial' && state.replyId) query.set('reply', String(state.replyId));
        if (direction === 'earlier') query.set('before', replies.firstElementChild?.dataset.threadReply || '');
        if (direction === 'later') query.set('after', String(state.latest));
        if (refresh.length) query.set('refresh', refresh.map(entry => entry.dataset.threadReply).join(','));
        try {
            const route = appPath(`/api/threads/${state.id}`);
            let response = await fetch(`${route}?${query}`, {signal: request.signal});
            if (current !== state || request.signal.aborted) return;
            const retryWithoutReply = response.status === 404 && direction === 'initial' && query.has('reply');
            if (retryWithoutReply) {
                response = await fetch(route, {signal: request.signal});
            }
            const data = await response.json();
            if (current !== state || request.signal.aborted) return;
            const belongsToChat = Number(data.chat_id) === state.chatId;
            if (!response.ok || !belongsToChat || !data.root || !Array.isArray(data.replies)) {
                status.textContent = uiActionError(data?.error, 'thread_load_failed');
                if ((response.ok && !belongsToChat) || [401, 403, 404].includes(response.status)) {
                    state.blocked = true;
                    form.hidden = true;
                    older.hidden = true;
                    follow.hidden = true;
                    state.upload?.abort();
                    delete dialog.dataset.loadedThreadId;
                    root.replaceChildren();
                    replies.replaceChildren();
                }
                return;
            }
            if (retryWithoutReply) state.replyId = null;
            dialog.dataset.loadedThreadId = String(state.id);
            follow.hidden = false;
            if (state.followVersion === followVersion && !state.followingPending) {
                follow.setAttribute('aria-pressed', String(data.following === true));
            }
            const rootRevision = JSON.stringify(data.root);
            if (rootRevision !== state.rootRevision) {
                root.replaceChildren(responseNode(data.root, 'article'));
                state.rootRevision = rootRevision;
            }
            form.hidden = !data.can_reply;
            if (direction === 'initial' && Array.isArray(data.pending_attachments)) {
                state.files = data.pending_attachments.map(normalizeAttachment).filter(Boolean);
                renderPendingFiles(state);
            }
            const previousHeight = history.scrollHeight;
            const atBottom = previousHeight - history.scrollTop - history.clientHeight < 24;
            if (state.mutationVersion !== mutationVersion) return;
            refreshReplies(data, refresh);
            data.replies.forEach(reply => addReply(reply));
            if (direction !== 'earlier') {
                state.latest = data.replies.at(-1)?.id ?? state.latest;
                if (direction === 'initial' && state.replyId) {
                    const target = replies.querySelector(`[data-thread-reply="${state.replyId}"]`);
                    if (target) {
                        target.setAttribute('aria-current', 'true');
                        target.tabIndex = -1;
                        target.focus({preventScroll: true});
                        target.scrollIntoView({block: 'center'});
                    }
                } else if (direction === 'initial' || (atBottom && !state.replyId)) {
                    history.scrollTop = history.scrollHeight;
                }
            } else {
                history.scrollTop += history.scrollHeight - previousHeight;
            }
            if (direction !== 'later') older.hidden = !data.has_older;
            if (!state.sendError && !state.upload && !state.removing) status.textContent = '';
            state.loaded = true;
        } catch {
            if (current === state && !request.signal.aborted && !state.sendError) {
                status.textContent = uiText('thread_load_failed');
            }
        } finally {
            state.request = null;
        }
    }

    function openThread(id, replyId = null) {
        const chatId = Number(currentChat?.id);
        if (!Number.isSafeInteger(id) || id <= 0 || !(chatId > 0) || dialog.open) return;
        reset();
        const state = {id, chatId, replyId, latest: 0, request: null, pending: null, followVersion: 0,
            mutationVersion: 0, refreshOffset: 0, files: [], reacting: new Set()};
        current = state;
        root.replaceChildren();
        replies.replaceChildren();
        older.hidden = true;
        form.hidden = true;
        follow.hidden = true;
        follow.disabled = false;
        submit.disabled = false;
        input.value = '';
        renderPendingFiles(state);
        status.textContent = uiText('thread_loading');
        dialog.showModal();
        load(state, 'initial');
        state.timer = setInterval(() => {
            if (document.visibilityState === 'visible') load(state, state.loaded ? 'later' : 'initial');
        }, 8000);
    }

    function openFromLocation() {
        const params = new URLSearchParams(location.search);
        const replyId = Number(params.get('reply'));
        openThread(Number(params.get('thread')), Number.isSafeInteger(replyId) && replyId > 0 ? replyId : null);
    }

    document.addEventListener('click', event => {
        const button = event.target.closest('button[data-thread-id]');
        if (button) openThread(Number(button.dataset.threadId));
    });

    older.addEventListener('click', () => {
        if (current && replies.firstElementChild) load(current, 'earlier');
    });
    follow.addEventListener('click', async () => {
        const state = current;
        if (!state || state.blocked || state.followingPending) return;
        const following = follow.getAttribute('aria-pressed') !== 'true';
        state.followingPending = true;
        state.followVersion += 1;
        follow.disabled = true;
        try {
            const result = await postForm(`/api/threads/${state.id}/follow`, {
                csrf_token: getCsrfToken(), following: following ? '1' : '0',
            }, {timeoutMs: 15000});
            if (current !== state) return;
            if (typeof result?.following === 'boolean') follow.setAttribute('aria-pressed', String(result.following));
            else status.textContent = uiActionError(result?.error, 'thread_follow_failed');
        } catch {
            if (current === state) status.textContent = uiText('thread_follow_failed');
        } finally {
            state.followingPending = false;
            state.followVersion += 1;
            if (current === state) follow.disabled = false;
        }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const state = current;
        const content = input.value.trim();
        if (!state || state.blocked || state.sending || state.upload || state.removing || (!content && !state.files.length)) return;
        const attachmentIds = state.files.map(file => file.id).join(',');
        if (state.pending?.content !== content || state.pending?.attachmentIds !== attachmentIds) {
            state.pending = {content, attachmentIds, key: crypto.randomUUID()};
        }
        state.sending = true;
        state.sendError = false;
        renderPendingFiles(state);
        status.textContent = '';
        try {
            const result = await postForm(`/api/threads/${state.id}`, {
                csrf_token: getCsrfToken(), content, client_key: state.pending.key, attachment_ids: attachmentIds,
            }, {timeoutMs: 15000});
            if (current !== state) return;
            if (!result?.reply) {
                state.sendError = true;
                status.textContent = uiActionError(result?.error, 'thread_send_failed');
                return;
            }
            addReply(result.reply);
            if (input.value.trim() === content) input.value = '';
            state.files = [];
            state.pending = null;
            input.focus();
            history.scrollTop = history.scrollHeight;
            load(state, 'later');
        } catch {
            if (current === state) {
                state.sendError = true;
                status.textContent = uiText('thread_send_failed');
            }
        } finally {
            state.sending = false;
            if (current === state) renderPendingFiles(state);
        }
    });
    dialog.querySelector('[data-thread-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        dialog.close();
    });
    dialog.addEventListener('close', () => {
        if (!dialog.open) reset();
    });
    registerRouteLifecycleHook('before', () => {
        if (dialog.open) dialog.close();
        reset();
    });
    registerRouteLifecycleHook('after', openFromLocation);
    queueMicrotask(openFromLocation);
}
