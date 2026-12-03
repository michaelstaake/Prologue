import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

function documentUpload() {
    const listeners = new Map();
    const status = { textContent: '' };
    const progress = { hidden: true };
    const selected = { textContent: '' };
    const input = {
        files: [],
        accept: '.pdf,.jpg',
        set value(value) { if (value === '') this.files = []; },
        focus() { this.focused = true; },
        dispatchEvent(event) { listeners.get(event.type)?.({ target: this }); },
    };
    const panel = { open: false };
    const activeClasses = new Set();
    const surface = {
        classList: {
            add: name => activeClasses.add(name),
            remove: name => activeClasses.delete(name),
        },
        contains(target) { return target === this || target === input; },
        dataset: { dropMany: 'Select one file at a time.', uploading: 'Uploading file…', invalidType: 'This file type is unavailable.' },
        querySelector(selector) {
            return {
                '#documents-upload': panel, '#documents-file': input, '#documents-upload-status': status,
                '#documents-selected-name': selected, '#documents-upload-progress': progress,
                '#documents-rename-dialog': this.renameDialog,
            }[selector];
        },
        closest(selector) { return selector === '[data-documents-page]' ? this : null; },
    };
    input.closest = surface.closest.bind(surface);
    input.matches = selector => selector === '#documents-file';
    const form = {
        closest: surface.closest.bind(surface),
        matches: selector => selector === '#documents-upload-form',
    };
    const document = {
        addEventListener: (name, listener) => listeners.set(name, listener),
        querySelector: surface.closest.bind(surface),
        documentElement: { classList: { add() {} } },
    };
    const browser = new Map();
    const window = { addEventListener: (name, listener) => browser.set(name, listener) };
    const asset = new URL('../public_html/assets/js/documents.js', import.meta.url);
    const context = createContext({ document, window, Event });
    runInContext(readFileSync(new URL('../public_html/assets/js/file-extensions.js', import.meta.url), 'utf8'), context);
    runInContext(existsSync(asset) ? readFileSync(asset, 'utf8') : '', context);
    return { listeners, browser, status, progress, selected, input, panel, form, surface, activeClasses };
}

test('a native Documents submission shows progress until the form resets or the page changes', () => {
    const { listeners, browser, status, progress, form } = documentUpload();
    const submit = {
        target: form,
        preventDefault() { assert.fail('Let the browser send the multipart form'); },
    };
    listeners.get('submit')({ ...submit, defaultPrevented: true });
    assert.equal(progress.hidden, true, 'A cancelled submission shows no progress');
    listeners.get('submit')(submit);
    assert.equal(progress.hidden, false);
    assert.equal(status.textContent, 'Uploading file…');

    listeners.get('reset')({ target: form });
    assert.equal(progress.hidden, true);
    assert.equal(status.textContent, '');

    listeners.get('submit')(submit);
    browser.get('pagehide')();
    assert.equal(progress.hidden, true);
    listeners.get('submit')(submit);
    browser.get('pageshow')({ persisted: true });
    assert.equal(progress.hidden, true);
    assert.equal(status.textContent, '');
});

test('only a file drag highlights Documents and the highlight clears on exit or drop', () => {
    const { listeners, activeClasses, input, surface } = documentUpload();
    const event = { target: surface, dataTransfer: { files: [], types: ['text/plain'] }, preventDefault() {} };
    listeners.get('dragover')(event);
    assert.equal(activeClasses.has('file-drop-active'), false);

    event.dataTransfer.types = ['Files'];
    listeners.get('dragover')(event);
    assert.equal(activeClasses.has('file-drop-active'), true);
    listeners.get('dragleave')({ ...event, relatedTarget: input });
    assert.equal(activeClasses.has('file-drop-active'), true);
    listeners.get('dragleave')({ ...event, relatedTarget: null });
    assert.equal(activeClasses.has('file-drop-active'), false);

    listeners.get('dragover')(event);
    listeners.get('drop')(event);
    assert.equal(activeClasses.has('file-drop-active'), false);
});

test('dropping a file opens the same deposit settings as the native file chooser', () => {
    const { listeners, selected, input, panel, surface } = documentUpload();
    assert.ok(listeners.has('drop'), 'Documents accepts drag-and-drop');
    let prevented = false;
    const files = [{ name: 'Report.pdf' }];
    listeners.get('drop')({
        target: surface, dataTransfer: { files, types: ['Files'] },
        preventDefault() { prevented = true; },
    });
    assert.equal(prevented, true);
    assert.equal(panel.open, true);
    assert.equal(input.files, files);
    assert.equal(input.focused, true);
    assert.equal(selected.textContent, 'Report.pdf');
});

test('a multiple-file drop reports the one-file limit without losing the previous choice', () => {
    const { listeners, input, panel, status, surface } = documentUpload();
    const previous = [{ name: 'Previous.pdf' }];
    input.files = previous;
    assert.ok(listeners.has('drop'), 'Documents checks the dropped selection');
    listeners.get('drop')({
        target: surface, dataTransfer: { files: [{ name: 'First.pdf' }, { name: 'Second.pdf' }], types: ['Files'] },
        preventDefault() {},
    });
    assert.equal(panel.open, true);
    assert.equal(input.files, previous);
    assert.equal(status.textContent, surface.dataset.dropMany);
});

test('Documents rejects a disabled extension on drop and picker change before submission', () => {
    const { listeners, input, selected, status, progress, surface } = documentUpload();
    const invalid = { name: 'report.pdf.disabled', type: 'application/pdf' };
    listeners.get('drop')({
        target: surface, dataTransfer: { files: [invalid], types: ['Files'] }, preventDefault() {},
    });
    assert.equal(input.files.length, 0);
    assert.equal(selected.textContent, '');
    assert.equal(status.textContent, surface.dataset.invalidType);
    assert.equal(progress.hidden, true);

    input.files = [invalid];
    listeners.get('change')({ target: input });
    assert.equal(input.files.length, 0);
    assert.equal(status.textContent, surface.dataset.invalidType);

    input.files = [{ name: 'photo.edited.JPEG' }];
    listeners.get('change')({ target: input });
    assert.equal(input.files.length, 1);
    assert.equal(selected.textContent, 'photo.edited.JPEG');
    assert.equal(status.textContent, '');
});

test('the rename dialog loads the selected document and resets when a different document opens', () => {
    const { listeners, surface } = documentUpload();
    const id = { value: '' };
    const display = { value: '' };
    const filename = { textContent: '' };
    const dialog = {
        querySelector: selector => ({ 'input[name="document"]': id, 'input[name="display_name"]': display,
            '[data-document-rename-original]': filename })[selector],
        showModal() { this.open = true; },
        close() { this.open = false; },
    };
    surface.renameDialog = dialog;
    const select = (name, original, documentId) => {
        const trigger = {
            dataset: { documentRename: documentId, originalName: original, displayName: name },
            focus() { this.focused = true; },
            closest(selector) {
                if (selector === '[data-document-rename]') return this;
                return surface.closest(selector);
            },
        };
        listeners.get('click')({ target: trigger });
        assert.equal(trigger.focused, true);
        assert.equal(dialog.open, true);
        assert.equal(id.value, documentId);
        assert.equal(display.value, name);
        assert.equal(filename.textContent, original);
    };
    select('Review', 'report.pdf', 'one');
    const cancel = { closest: selector => ({ '[data-document-rename-cancel]': cancel, '#documents-rename-dialog': dialog })[selector] };
    listeners.get('click')({ target: cancel });
    assert.equal(dialog.open, false);
    select('', 'new.pdf', 'two');
});
