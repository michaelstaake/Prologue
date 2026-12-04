(() => {
    'use strict';

    document.documentElement.classList.add('documents-enhanced');

    const selectionAnchors = new WeakMap();
    const documentDragType = 'application/x-causette-documents';
    let activeDrag = null;
    let activeDestination = null;

    function fileCheckboxes(page) {
        return Array.from(page.querySelectorAll('[data-document-select]'));
    }

    function updateSelection(page) {
        const checkboxes = fileCheckboxes(page);
        const selected = checkboxes.filter(input => input.checked);
        const all = page.querySelector('[data-documents-select-all]');
        all.checked = selected.length === checkboxes.length;
        all.indeterminate = selected.length > 0 && !all.checked;
        page.querySelector('[data-documents-selection-count]').textContent = selected.length
            ? page.dataset.selectionCount.replace('{count}', selected.length) : '';
        for (const button of page.querySelectorAll('[data-batch-action]')) {
            const action = button.dataset.batchAction;
            button.disabled = !selected.length
                || (action === 'move' && selected.some(input => input.dataset.canMove !== '1'))
                || (action === 'delete' && selected.some(input => input.dataset.canDelete !== '1'));
        }
    }

    function setDestination(destination) {
        activeDestination?.classList.remove('documents-drop-target');
        activeDestination = destination;
        destination?.classList.add('documents-drop-target');
    }

    function documentDropDestination(event) {
        if (!activeDrag || !event.dataTransfer?.types.includes(documentDragType)) return null;
        const destination = event.target.closest?.('[data-document-drop-folder]');
        return destination?.closest('[data-documents-page]') === activeDrag.page ? destination : null;
    }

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

    function validateFiles(page, input, files) {
        const totalBytes = Array.from(files).reduce((total, file) => total + file.size, 0);
        let error = '';
        if (files.length > Number(page.dataset.uploadLimit)) error = page.dataset.dropMany;
        else if (!filesMatchAcceptedExtensions(files, input.accept)) error = page.dataset.invalidType;
        else if (files.length > 1 && totalBytes > Number(page.dataset.uploadBatchBytes)) error = page.dataset.batchBytes;
        if (!error) return true;
        input.value = '';
        page.querySelector('#documents-selected-name').textContent = '';
        page.querySelector('#documents-upload-status').textContent = error;
        return false;
    }

    document.addEventListener('dragstart', (event) => {
        const row = event.target.closest?.('[data-document-drag]');
        if (!row || !event.dataTransfer) return;
        const page = row.closest('[data-documents-page]');
        const checkboxes = fileCheckboxes(page);
        const dragged = checkboxes.find(input => input.value === row.dataset.documentDrag);
        if (!dragged) return;
        const files = dragged.checked ? checkboxes.filter(input => input.checked) : [dragged];
        if (files.some(input => input.dataset.canMove !== '1')) {
            event.preventDefault();
            return;
        }
        activeDrag = { page, files };
        event.dataTransfer.setData(documentDragType, 'move');
        event.dataTransfer.effectAllowed = 'move';
    });

    document.addEventListener('dragend', () => {
        activeDrag = null;
        setDestination(null);
    });

    document.addEventListener('dragover', (event) => {
        const destination = documentDropDestination(event);
        if (destination) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            setDestination(destination);
            return;
        }
        setDestination(null);
        const page = fileDropPage(event);
        if (!page) return;
        event.preventDefault();
        page.classList.add('file-drop-active');
        event.dataTransfer.dropEffect = 'copy';
    });

    document.addEventListener('dragleave', (event) => {
        if (activeDestination && !activeDestination.contains(event.relatedTarget)) setDestination(null);
        const page = fileDropPage(event);
        if (page && !page.contains(event.relatedTarget)) page.classList.remove('file-drop-active');
    });

    document.addEventListener('drop', (event) => {
        const destination = documentDropDestination(event);
        if (destination) {
            event.preventDefault();
            const { page, files } = activeDrag;
            activeDrag = null;
            setDestination(null);
            for (const input of fileCheckboxes(page)) input.checked = files.includes(input);
            updateSelection(page);
            const form = page.querySelector('#documents-batch-form');
            form.elements.namedItem('folder').value = destination.dataset.documentDropFolder;
            const submit = page.querySelector('[data-batch-move-confirm]');
            submit.disabled = false;
            form.requestSubmit(submit);
            submit.disabled = true;
            return;
        }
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
        if (!validateFiles(page, input, files)) return;
        try {
            input.files = files;
        } catch {
            status.textContent = page.dataset.dropUnsupported;
            return;
        }
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });

    document.addEventListener('change', (event) => {
        if (event.target.matches?.('[data-batch-destination]')) {
            event.target.closest('dialog').querySelector('[data-batch-move-confirm]').disabled = !event.target.value;
            return;
        }
        if (!event.target.matches?.('#documents-file')) return;
        const page = event.target.closest('[data-documents-page]');
        setUploadPending(page, false);
        if (!validateFiles(page, event.target, event.target.files)) return;
        page.querySelector('#documents-selected-name').textContent = Array.from(event.target.files, file => file.name).join(', ');
    });

    document.addEventListener('reset', (event) => {
        if (event.defaultPrevented || !event.target.matches?.('#documents-upload-form')) return;
        const page = event.target.closest('[data-documents-page]');
        page.querySelector('#documents-selected-name').textContent = '';
        setUploadPending(page, false);
    });

    document.addEventListener('click', (event) => {
        const selection = event.target.closest?.('[data-document-select]');
        if (selection) {
            const page = selection.closest('[data-documents-page]');
            const boxes = fileCheckboxes(page);
            const anchor = boxes.indexOf(selectionAnchors.get(page));
            const index = boxes.indexOf(selection);
            if (event.shiftKey && anchor >= 0) {
                for (const input of boxes.slice(Math.min(index, anchor), Math.max(index, anchor) + 1)) {
                    input.checked = selection.checked;
                }
            }
            selectionAnchors.set(page, selection);
            updateSelection(page);
            return;
        }

        const selectAll = event.target.closest?.('[data-documents-select-all]');
        if (selectAll) {
            const page = selectAll.closest('[data-documents-page]');
            for (const input of fileCheckboxes(page)) input.checked = selectAll.checked;
            selectionAnchors.delete(page);
            updateSelection(page);
            return;
        }

        const batchCancel = event.target.closest?.('[data-batch-cancel]');
        if (batchCancel) {
            batchCancel.closest('dialog').close();
            return;
        }

        const batchTrigger = event.target.closest?.('[data-batch-dialog]');
        if (batchTrigger) {
            const dialog = document.getElementById(batchTrigger.dataset.batchDialog);
            const destination = dialog.querySelector('[data-batch-destination]');
            if (destination) {
                destination.value = '';
                dialog.querySelector('[data-batch-move-confirm]').disabled = true;
            }
            batchTrigger.focus();
            dialog.showModal();
            return;
        }

        const moveConfirm = event.target.closest?.('[data-batch-move-confirm]');
        if (moveConfirm) {
            const destination = moveConfirm.closest('dialog').querySelector('[data-batch-destination]');
            moveConfirm.form.elements.namedItem('folder').value = destination.value;
            return;
        }

        const colorCancel = event.target.closest?.('[data-folder-color-cancel]');
        if (colorCancel) {
            colorCancel.closest('#documents-folder-color-dialog').close();
            return;
        }

        const folderColor = event.target.closest?.('[data-folder-color-edit]');
        if (folderColor) {
            const dialog = folderColor.closest('[data-documents-page]').querySelector('#documents-folder-color-dialog');
            const form = dialog.querySelector('form');
            form.elements.namedItem('folder').value = folderColor.dataset.folderColorEdit;
            form.elements.namedItem('color').value = folderColor.dataset.folderColor;
            dialog.querySelector('[data-folder-color-name]').textContent = folderColor.dataset.folderName;
            folderColor.focus();
            dialog.showModal();
            form.querySelector('input[name="color"]:checked')?.focus();
            return;
        }

        const renameCancel = event.target.closest?.('[data-document-rename-cancel]');
        if (renameCancel) {
            renameCancel.closest('#documents-rename-dialog').close();
            return;
        }

        const rename = event.target.closest?.('[data-document-rename]');
        if (rename) {
            const dialog = rename.closest('[data-documents-page]').querySelector('#documents-rename-dialog');
            dialog.querySelector('input[name="document"]').value = rename.dataset.documentRename;
            dialog.querySelector('input[name="display_name"]').value = rename.dataset.displayName;
            dialog.querySelector('[data-document-rename-original]').textContent = rename.dataset.originalName;
            rename.focus();
            dialog.showModal();
            return;
        }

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
        if (event.persisted) {
            clearUploadProgress();
            const page = document.querySelector('[data-documents-page]');
            if (page?.querySelector('#documents-batch-form')) updateSelection(page);
        }
    });

    globalThis.window?.registerRouteLifecycleHook?.('after', () => {
        const link = document.getElementById('documents-sidebar-link');
        if (!link) return;
        if (new URL(link.href).pathname === window.location.pathname) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    });
})();
