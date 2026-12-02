(() => {
    'use strict';

    const boundForms = new WeakSet();
    const saveQueues = new Map();

    const formValues = form => new URLSearchParams(new FormData(form));

    function changedFields(previous, current) {
        return [...new Set([...previous.keys(), ...current.keys()])].filter(name => {
            const before = previous.getAll(name);
            const after = current.getAll(name);
            return before.length !== after.length || before.some((value, index) => value !== after[index]);
        });
    }

    function applySettings(form, submitted, result, hasMoreChanges) {
        const kind = form.dataset.autosave;
        if (kind === 'preferences') {
            window.TOP_LOADING_BAR_ENABLED = result.topLoadingBar;
            window.SYSTEM_MESSAGES_AUTO_COMBINE_ENABLED = result.combineSystemMessages;
            document.body.classList.toggle('app-font-large', result.fontSize === 'large');
        } else if (kind === 'timezone') {
            window.USER_TIMEZONE = result.timezone;
            window.refreshUtcTimestamps?.();
        } else if (kind === 'video' && window.CAUSETTE_CALLS?.videoQuality) {
            window.CAUSETTE_CALLS.videoQuality[submitted.get('media')] = result.quality;
        } else if (kind === 'display') {
            const root = document.documentElement;
            const displayFields = {
                theme: 'themePreference', date_format: 'dateFormat', time_format: 'timeFormat',
                message_density: 'messageDensity', chat_width: 'chatWidth', chat_open_at: 'chatOpenAt',
                image_preview: 'imagePreview', unread_grouping: 'unreadGrouping',
            };
            for (const [serverKey, dataKey] of Object.entries(displayFields)) {
                root.dataset[dataKey] = result.display[serverKey];
            }
            window.dispatchEvent(new Event('causette:theme-preference'));
            window.refreshUtcTimestamps?.();
            if (result.language !== root.lang && !hasMoreChanges && form.isConnected) {
                const savedDisplayModal = form.closest('[role="dialog"]').id;
                window.history.replaceState({ ...window.history.state, savedDisplayModal }, '');
                window.location.reload();
            }
        }
    }

    function bind() {
        document.querySelectorAll('form[data-autosave]').forEach(form => {
            if (boundForms.has(form) || new URL(form.action).origin !== window.location.origin) return;
            boundForms.add(form);

            const submit = form.querySelector('[type="submit"]');
            const status = document.createElement('p');
            status.className = 'text-sm';
            status.setAttribute('role', 'status');
            status.setAttribute('data-autosave-status', '');
            form.append(status);
            submit.hidden = true;

            const labels = window.CAUSETTE_UI.labels;
            let previous = formValues(form);
            const identity = form.dataset.autosave === 'video' ? previous.get('media') : '';
            const key = JSON.stringify([form.action, identity, previous.get('csrf_token')]);
            let queue = saveQueues.get(key);
            if (!queue) {
                queue = { body: previous, revision: 0, pending: null, saving: false, failedFields: new Set() };
                saveQueues.set(key, queue);
            } else if (!queue.saving && queue.pending === null) {
                queue.body = previous;
                queue.failedFields.clear();
            }

            const showStatus = (message, failed = false) => {
                status.textContent = message;
                status.classList.toggle('text-red-300', failed);
                status.classList.toggle('text-zinc-300', !failed);
                submit.hidden = !failed;
            };

            const showResult = (message, failed = false) => {
                showStatus(message, failed);
                if (!form.isConnected || form.closest('[role="dialog"]')?.classList.contains('hidden')) {
                    window.showToast?.(message, failed ? 'error' : 'success');
                }
            };
            if (form.hasAttribute('data-autosave-confirmed')) showStatus(labels.notification_settings_saved);
            const view = { form, showResult };
            queue.view = view;
            if (queue.saving) showStatus(labels.notification_settings_saving);

            async function savePending() {
                if (queue.saving || queue.pending === null) return;
                queue.saving = true;
                const submitted = queue.pending;
                queue.pending = null;
                const requestBody = new URLSearchParams(submitted.body);
                for (const name of submitted.fields) requestBody.append('settings_changed[]', name);

                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        mode: 'same-origin',
                        redirect: 'error',
                        headers: {
                            'Accept': 'application/json',
                            'X-Causette-Settings': 'autosave',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: requestBody,
                        keepalive: true,
                    });
                    const result = await response.json();
                    const latest = submitted.revision === queue.revision;
                    if (response.ok && result?.success === true) {
                        queue.failedFields.clear();
                        applySettings(queue.view.form, submitted.body, result, !latest);
                        if (latest) queue.view.showResult(labels.notification_settings_saved);
                        return;
                    }
                    if (latest) {
                        const message = response.status === 422 ? form.dataset.saveValidation : null;
                        queue.view.showResult(message || labels.notification_settings_save_failed, true);
                    }
                    markFailed(submitted.fields);
                } catch {
                    markFailed(submitted.fields);
                    if (submitted.revision === queue.revision) {
                        queue.view.showResult(labels.notification_settings_save_failed, true);
                    }
                } finally {
                    queue.saving = false;
                    void savePending();
                }
            }

            function markFailed(fields) {
                const retry = queue.pending?.fields ?? queue.failedFields;
                for (const name of fields) retry.add(name);
            }

            function save() {
                if (queue.view !== view) return;
                if (!form.checkValidity()) {
                    queue.revision += 1;
                    showResult(labels.failed_to_save_settings, true);
                    return;
                }

                const current = formValues(form);
                const fields = changedFields(previous, current);
                previous = current;
                const dirty = new Set([...queue.failedFields, ...(queue.pending?.fields ?? []), ...fields]);
                if (dirty.size === 0) return;
                const body = new URLSearchParams(queue.body);
                for (const name of fields) {
                    body.delete(name);
                    for (const value of current.getAll(name)) body.append(name, value);
                }
                queue.body = body;
                queue.revision += 1;
                queue.pending = { body, fields: dirty, revision: queue.revision };
                showStatus(labels.notification_settings_saving);
                void savePending();
            }

            form.addEventListener('change', event => {
                if (event.target.name) save();
            });
            form.addEventListener('causette:settings-change', save);
            form.addEventListener('submit', event => {
                event.preventDefault();
                save();
            });
        });
    }

    bind();
    window.registerRouteLifecycleHook('after', bind);
})();
