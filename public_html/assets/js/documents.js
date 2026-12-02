(() => {
    'use strict';

    document.documentElement.classList.add('documents-enhanced');

    function fileDropPage(event) {
        return event.dataTransfer?.types.includes('Files')
            ? event.target.closest?.('[data-documents-page]')
            : null;
    }

    function setUploadPending(page, pending) {
        page.querySelector('#documents-upload-progress').hidden = !pending;
        page.querySelector('#documents-upload-status').textContent = pending ? page.dataset.uploading : '';
    }

    function clearUploadProgress() {
        const page = document.querySelector('[data-documents-page]');
        if (page) setUploadPending(page, false);
    }

    document.addEventListener('dragover', (event) => {
        const page = fileDropPage(event);
        if (!page) return;
        event.preventDefault();
        page.classList.add('file-drop-active');
        event.dataTransfer.dropEffect = 'copy';
    });

    document.addEventListener('dragleave', (event) => {
        const page = fileDropPage(event);
        if (page && !page.contains(event.relatedTarget)) page.classList.remove('file-drop-active');
    });

    document.addEventListener('drop', (event) => {
        const page = fileDropPage(event);
        if (!page) return;
        event.preventDefault();
        page.classList.remove('file-drop-active');

        const input = page.querySelector('#documents-file');
        const status = page.querySelector('#documents-upload-status');
        const files = event.dataTransfer.files;
        page.querySelector('#documents-upload').open = true;
        input.focus();
        if (files.length === 0) return;
        setUploadPending(page, false);
        if (files.length > 1) {
            status.textContent = page.dataset.dropMany;
            return;
        }
        try {
            input.files = files;
        } catch {
            status.textContent = page.dataset.dropUnsupported;
            return;
        }
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });

    document.addEventListener('change', (event) => {
        if (!event.target.matches?.('#documents-file')) return;
        const page = event.target.closest('[data-documents-page]');
        page.querySelector('#documents-selected-name').textContent = event.target.files[0]?.name ?? '';
        setUploadPending(page, false);
    });

    document.addEventListener('reset', (event) => {
        if (event.defaultPrevented || !event.target.matches?.('#documents-upload-form')) return;
        const page = event.target.closest('[data-documents-page]');
        page.querySelector('#documents-selected-name').textContent = '';
        setUploadPending(page, false);
    });

    document.addEventListener('click', (event) => {
        const cancel = event.target.closest?.('[data-document-move-cancel]');
        if (cancel) {
            cancel.closest('#documents-move-dialog').close();
            return;
        }

        const trigger = event.target.closest?.('[data-document-move]');
        if (!trigger) return;

        const dialog = trigger.closest('[data-documents-page]').querySelector('#documents-move-dialog');
        dialog.querySelector('input[name="document"]').value = trigger.dataset.documentMove;
        dialog.querySelector('select[name="folder"]').value = '';
        dialog.querySelector('[data-document-move-name]').textContent = trigger.dataset.documentName;
        trigger.focus();
        dialog.showModal();
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (form.matches?.('#documents-upload-form')) {
            if (!event.defaultPrevented) setUploadPending(form.closest('[data-documents-page]'), true);
            return;
        }
        if (!form.matches?.('#documents-filter-form') || typeof window.navigateApp !== 'function') return;

        event.preventDefault();
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();
        void window.navigateApp(url.pathname + url.search);
    });

    globalThis.window?.addEventListener('pagehide', clearUploadProgress);
    globalThis.window?.addEventListener('pageshow', (event) => {
        if (event.persisted) clearUploadProgress();
    });

    globalThis.window?.registerRouteLifecycleHook?.('after', () => {
        const link = document.getElementById('documents-sidebar-link');
        if (!link) return;
        if (new URL(link.href).pathname === window.location.pathname) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    });
})();
