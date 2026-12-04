const assert = require('node:assert/strict');
const { readFile } = require('node:fs/promises');
const { chromium } = require('playwright');

// Run against a disposable, freshly seeded Documents fixture. This workflow purges shared uploads.
const origin = process.env.CAUSETTE_DOCUMENTS_BROWSER_ORIGIN || 'https://localhost:38943';
const adminPassword = 'fixture-only-password';
const privateGroup = 'Private fixture';
const fixturePng = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWNUaS1mYGBgYmBgYGBgAAANKwEgWEq+JwAAAABJRU5ErkJggg==',
    'base64',
);

const dropPng = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWPMs9/CwMDAxMDAwMDAAAAQcAFl/E7bQgAAAABJRU5ErkJggg==',
    'base64',
);

function samplePdf() {
    let pdf = '%PDF-1.4\n';
    const offsets = [0];
    const drawing = '0 0 1 rg\n20 20 80 80 re f\n';
    for (const body of [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R >>',
        `<< /Length ${drawing.length} >>\nstream\n${drawing}endstream`,
    ]) {
        offsets.push(pdf.length);
        pdf += `${offsets.length - 1} 0 obj\n${body}\nendobj\n`;
    }
    const table = pdf.length;
    pdf += `xref\n0 ${offsets.length}\n0000000000 65535 f \n`;
    for (const offset of offsets.slice(1)) pdf += `${String(offset).padStart(10, '0')} 00000 n \n`;
    pdf += `trailer\n<< /Size ${offsets.length} /Root 1 0 R >>\nstartxref\n${table}\n%%EOF\n`;
    return Buffer.from(pdf);
}

async function submit(page, pathname, button) {
    const [response] = await Promise.all([
        page.waitForResponse(item => new URL(item.url()).pathname === pathname && item.request().method() === 'POST'),
        button.click(),
    ]);
    assert.ok([302, 303].includes(response.status()), pathname + ' should redirect after submission');
    await page.waitForLoadState('domcontentloaded');
}

async function newPage(browser, language, errors) {
    const context = await browser.newContext({
        baseURL: origin,
        ignoreHTTPSErrors: true,
        serviceWorkers: 'block',
        locale: language === 'fr' ? 'fr-FR' : 'en-US',
    });
    await context.route('**/*', route =>
        new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    page.setDefaultTimeout(10000);
    return page;
}

async function login(browser, username, password, language, errors) {
    const page = await newPage(browser, language, errors);
    await page.goto(origin + '/login?lang=' + language);
    await page.locator('input[name=identifier]').fill(username);
    await page.locator('input[name=password]').fill(password);
    await submit(page, '/login', page.locator('form:has(input[name=identifier]) button[type=submit]'));
    await page.waitForURL(url => url.pathname !== '/login');
    return page;
}

async function openSettings(page) {
    await page.goto(origin + '/settings');
    const modal = page.getByRole('dialog', { name: 'Documents' });
    if (!await modal.isVisible()) {
        await page.getByRole('button', { name: 'Documents', exact: true }).click();
    }
    await modal.waitFor();
    return modal;
}

function sharedRow(page, filename) {
    const filenameLink = page.locator('.documents-file-name').filter({ hasText: filename });
    return page.locator('.documents-row').filter({
        has: filenameLink,
    });
}

async function openDocuments(page, locale, group = false) {
    const route = '/documents' + (group ? '?group=all' : '');
    const response = await page.goto(origin + route);
    assert.equal(response.status(), 200);
    await page.getByRole('heading', { name: 'Documents', exact: true }).waitFor();
    assert.equal(await page.locator('html').getAttribute('lang'), locale);
}

async function upload(page, filename, {
    ephemeral = false, memberDelete = false, fromDrop = false, buffer = fixturePng, mime = 'image/png',
    expectSuccess = true, storedName = filename,
} = {}) {
    const form = page.locator('#documents-upload-form');
    if (fromDrop) {
        const transfer = await page.evaluateHandle(({ bytes, filename }) => {
            const data = new DataTransfer();
            data.items.add(new File([new Uint8Array(bytes)], filename, { type: 'image/png' }));
            return data;
        }, { bytes: [...dropPng], filename });
        try {
            await page.locator('[data-documents-page]').dispatchEvent('drop', { dataTransfer: transfer });
        } finally {
            await transfer.dispose();
        }
        assert.equal(await page.locator('#documents-selected-name').textContent(), filename);
    } else {
        if (await page.locator('#documents-upload').getAttribute('open') === null) {
            await page.getByText('Ajouter des fichiers', { exact: true }).click();
        }
        await form.getByLabel('Fichier(s) à déposer').setInputFiles({
            name: filename,
            mimeType: mime,
            buffer,
        });
    }

    const expires = form.getByRole('checkbox', { name: 'Expiration', exact: true });
    const duration = form.getByRole('combobox', { name: 'Expire après' });
    const canDelete = form.getByLabel('Autoriser les autres membres à supprimer ces fichiers');
    assert.equal(await expires.isChecked(), false);
    assert.equal(await duration.isHidden(), true);
    assert.equal(await canDelete.isChecked(), false);
    if (ephemeral) {
        await expires.check();
        assert.equal(await duration.isVisible(), true);
        assert.equal(await duration.inputValue(), 'month');
        assert.deepEqual(await duration.locator('option').allTextContents(), ['1 jour', '1 semaine', '1 mois', '1 an']);
        await duration.selectOption('week');
    }
    if (memberDelete) await canDelete.check();
    await submit(page, '/documents/upload', form.getByRole('button', { name: 'Déposer', exact: true }));
    if (!expectSuccess) {
        await page.locator('[data-documents-page] [role=alert]').waitFor();
        assert.equal(await sharedRow(page, filename).count(), 0, 'A refused upload leaves no document');
        return;
    }
    await page.getByText('Fichier déposé.', { exact: true }).waitFor();
    await sharedRow(page, storedName).waitFor();
}

async function download(page, link, expectedName) {
    const address = await link.getAttribute('href');
    assert.ok(address);
    const response = await page.request.get(address);
    assert.equal(response.status(), 200);
    assert.match(response.headers()['content-disposition'] ?? '', /^attachment\b/i);
    assert.equal((await response.body()).subarray(0, 8).toString('hex'), '89504e470d0a1a0a');

    const [saved] = await Promise.all([page.waitForEvent('download'), link.click()]);
    assert.equal(saved.suggestedFilename(), expectedName);
    assert.deepEqual(await readFile(await saved.path()), await response.body());
    return address;
}

async function preview(page, link, mime = 'image/png') {
    const address = await link.getAttribute('href');
    assert.ok(address?.endsWith('?preview=1'));
    const response = await page.request.get(address);
    assert.equal(response.status(), 200);
    assert.equal(response.headers()['content-disposition'], 'inline');
    assert.equal(response.headers()['content-type'], mime);
    assert.match(response.headers()['cache-control'], /no-store/);
    assert.equal(response.headers()['x-content-type-options'], 'nosniff');
    assert.match(response.headers()['content-security-policy'], /sandbox/);
    const [tab] = await Promise.all([page.waitForEvent('popup'), link.click()]);
    await tab.waitForLoadState('domcontentloaded');
    if (mime === 'application/pdf') {
        await tab.waitForFunction(() => document.querySelector('embed[type="application/pdf"]') !== null);
    } else {
        await tab.waitForFunction(() => document.querySelector('img')?.naturalWidth > 0);
    }
    await tab.close();
    return address;
}

async function exerciseFolders(member, guest, filename) {
    const firstFolder = 'Dossier de conception';
    const secondFolder = 'Dossier de validation';
    const newFolder = member.getByText('Nouveau dossier', { exact: true });

    async function createFolder(name) {
        await newFolder.click();
        await member.getByLabel('Nom du dossier').fill(name);
        await submit(member, '/documents/folder/create', member.getByRole('button', { name: 'Créer le dossier' }));
        await member.getByText('Dossier créé.', { exact: true }).waitFor();
        assert.ok(new URL(member.url()).searchParams.get('folder'));
        assert.equal(await newFolder.count(), 0, 'Folders are only created at the root');
        return member.url();
    }

    const firstAddress = await createFolder(firstFolder);
    const colorPicker = member.getByRole('button', { name: 'Changer la couleur du dossier ' + firstFolder });
    const palette = member.getByRole('dialog', { name: 'Couleur du dossier' });
    await colorPicker.click();
    assert.equal(await palette.getByRole('radio').count(), 8);
    assert.equal(await palette.getByRole('radio', { name: 'Par défaut' }).isChecked(), true);
    const folderId = new URL(firstAddress).searchParams.get('folder');
    assert.equal((await member.request.post('/documents/folder/color', { form: { folder: folderId, color: 'violet' } })).status(), 403);
    await palette.getByRole('radio', { name: 'Violet' }).check();
    await submit(member, '/documents/folder/color', palette.getByRole('button', { name: 'Enregistrer', exact: true }));
    await member.getByText('Couleur du dossier enregistrée.', { exact: true }).waitFor();
    assert.equal(member.url(), firstAddress);
    assert.equal(await member.locator('.documents-current-folder [data-document-tone]').getAttribute('data-document-tone'), 'violet');
    await colorPicker.click();
    assert.equal(await palette.getByRole('radio', { name: 'Violet' }).isChecked(), true);
    await member.keyboard.press('Escape');
    await palette.waitFor({ state: 'hidden' });
    assert.equal(await colorPicker.evaluate(button => button === document.activeElement), true);
    await guest.goto(firstAddress);
    assert.equal(await guest.locator('.documents-current-folder [data-document-tone="violet"]').count(), 1);
    assert.equal(await guest.getByRole('button', { name: 'Change folder color for ' + firstFolder }).count(), 0);

    const fromFolder = 'Déposé depuis le dossier.png';
    await upload(member, fromFolder);
    assert.equal(new URL(member.url()).searchParams.has('folder'), false, 'Uploads from a folder land at the root');
    const secondAddress = await createFolder(secondFolder);
    await member.getByRole('link', { name: 'Racine', exact: true }).click();
    await sharedRow(member, filename).waitFor();

    async function moveFile(destination) {
        const move = sharedRow(member, filename).getByRole('button', { name: 'Déplacer ' + filename });
        const dialog = member.getByRole('dialog', { name: 'Déplacer le fichier' });
        await move.click();
        await dialog.waitFor();
        await member.keyboard.press('Escape');
        await dialog.waitFor({ state: 'hidden' });
        assert.equal(await move.evaluate(button => button === document.activeElement), true, 'Closing the dialog returns focus to Move');
        await move.click();
        await dialog.getByLabel('Destination').selectOption({ label: destination });
        await submit(member, '/documents/move', dialog.getByRole('button', { name: 'Déplacer', exact: true }));
        await member.getByText('Fichier déplacé.', { exact: true }).waitFor();
        assert.equal(await sharedRow(member, filename).count(), 0, 'The moved document leaves its source listing');
    }

    await moveFile(firstFolder);
    await member.getByRole('link', { name: firstFolder, exact: true }).click();
    await sharedRow(member, filename).waitFor();
    assert.equal(new URL(member.url()).pathname + new URL(member.url()).search, new URL(firstAddress).pathname + new URL(firstAddress).search);
    assert.equal(await sharedRow(member, fromFolder).count(), 0, 'The upload stayed at the root');
    await moveFile(secondFolder);
    await member.goto(secondAddress);
    await sharedRow(member, filename).waitFor();
    await guest.goto(secondAddress);
    await sharedRow(guest, filename).waitFor();
    assert.equal(await guest.getByRole('button', { name: 'Move ' + filename }).count(), 0, 'A different member cannot move the file');
    assert.equal(await guest.getByText('Delete folder', { exact: true }).count(), 0, 'A different member cannot delete the folder');

    const row = sharedRow(member, filename);
    const rename = row.getByRole('button', { name: 'Choisir un nom d’affichage pour ' + filename });
    assert.equal(await rename.evaluate(button => button.nextElementSibling.classList.contains('documents-move')), true);
    await rename.click();
    const renameDialog = member.getByRole('dialog', { name: 'Choisir un nom d’affichage' });
    const nameField = renameDialog.getByRole('textbox', { name: 'Nom d’affichage' });
    const prettyName = 'Plan & validation';
    assert.equal(await nameField.inputValue(), '');
    const id = await renameDialog.locator('input[name=document]').inputValue();
    const invalidCsrf = await member.request.post('/documents/rename', { form: { document: id, display_name: prettyName } });
    assert.equal(invalidCsrf.status(), 403, 'A rename without CSRF proof is refused');
    await nameField.fill(prettyName);
    await submit(member, '/documents/rename', renameDialog.getByRole('button', { name: 'Enregistrer', exact: true }));
    await member.getByText('Nom d’affichage enregistré.', { exact: true }).waitFor();
    assert.equal(new URL(member.url()).search, new URL(secondAddress).search, 'Renaming retains the active folder');
    const namedRow = sharedRow(member, prettyName);
    assert.equal(await namedRow.locator('.documents-original-name').textContent(), `(${filename})`);
    assert.equal(await namedRow.locator('a.documents-download').getAttribute('download'), filename);
    const fontSizes = await namedRow.evaluate(element => ['.documents-file-name', '.documents-original-name']
        .map(selector => parseFloat(getComputedStyle(element.querySelector(selector)).fontSize)));
    assert.ok(fontSizes[1] < fontSizes[0], 'The original filename uses a smaller font');
    await guest.reload();
    const guestNamedRow = sharedRow(guest, prettyName);
    await guestNamedRow.waitFor();
    assert.equal(await guestNamedRow.locator('[data-document-rename]').count(), 0, 'Other members see the name without a rename button');
    await namedRow.locator('[data-document-rename]').click();
    assert.equal(await nameField.inputValue(), prettyName);
    await nameField.fill('');
    await submit(member, '/documents/rename', renameDialog.getByRole('button', { name: 'Enregistrer', exact: true }));
    await member.getByText('Nom d’affichage enregistré.', { exact: true }).waitFor();
    assert.equal(await sharedRow(member, filename).locator('.documents-original-name').count(), 0, 'Clearing the name removes the duplicate filename');

    await member.getByText('Supprimer le dossier', { exact: true }).click();
    await submit(member, '/documents/folder/delete', member.getByRole('button', { name: 'Supprimer', exact: true }));
    await member.getByText('Dossier supprimé.', { exact: true }).waitFor();
    assert.equal(new URL(member.url()).searchParams.has('folder'), false);
    await sharedRow(member, filename).waitFor();
    assert.equal(await member.getByRole('link', { name: secondFolder, exact: true }).count(), 0);
}

async function exerciseDocumentTypeVerification(admin, member) {
    const bytes = Buffer.from('Plain text for the file type test.\n');
    const filename = 'Type fixture.pdf';
    const file = { buffer: bytes, mime: 'application/pdf' };
    const verification = 'form[action$="/admin/documents/verification"]';
    async function setVerification(value) {
        const form = (await openSettings(admin)).locator(verification);
        const setting = form.locator('select[name=verify_content]');
        assert.equal(await setting.inputValue(), value === '0' ? '1' : '0');
        await setting.selectOption(value);
        await submit(admin, '/admin/documents/verification', form.getByRole('button', { name: 'Save Changes', exact: true }));
        assert.equal(await (await openSettings(admin)).locator(verification).locator('select[name=verify_content]').inputValue(), value);
    }

    await openDocuments(member, 'fr');
    await upload(member, filename, { ...file, expectSuccess: false });
    await setVerification('0');
    await upload(member, filename, file);
    const row = sharedRow(member, filename);
    assert.equal(await row.locator('a.documents-file-name').count(), 0, 'An unchecked mismatch has no preview link');
    const address = await row.locator('.documents-download').getAttribute('href');
    assert.ok(address);
    const previewResponse = await member.request.get(address + '?preview=1');
    assert.equal(previewResponse.status(), 200);
    assert.equal(previewResponse.headers()['content-type'], 'application/octet-stream');
    assert.match(previewResponse.headers()['content-disposition'], /^attachment\b/i);
    assert.equal(previewResponse.headers()['x-content-type-options'], 'nosniff');
    assert.deepEqual(await previewResponse.body(), bytes);
    const form = member.locator('#documents-upload-form');
    const picker = form.locator('#documents-file');
    const unsupported = { name: 'Unlisted type.txt', mimeType: 'text/plain', buffer: bytes };
    if (await member.locator('#documents-upload').getAttribute('open') === null) {
        await member.getByText('Ajouter des fichiers', { exact: true }).click();
    }
    let uploadRequests = 0;
    const recordUpload = request => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/documents/upload') uploadRequests++;
    };
    member.on('request', recordUpload);
    try {
        await picker.setInputFiles(unsupported);
        await member.getByText('Ce type de fichier est indisponible.', { exact: true }).waitFor();
        assert.equal(await picker.evaluate(input => input.files.length), 0);
        const transfer = await member.evaluateHandle(name => {
            const data = new DataTransfer();
            data.items.add(new File(['Disabled extension'], name, { type: 'text/plain' }));
            return data;
        }, unsupported.name);
        try {
            await member.locator('[data-documents-page]').dispatchEvent('drop', { dataTransfer: transfer });
        } finally {
            await transfer.dispose();
        }
        assert.equal(await picker.evaluate(input => input.files.length), 0);
        assert.equal(await member.locator('#documents-upload-status').textContent(), 'Ce type de fichier est indisponible.');
        assert.equal(uploadRequests, 0);
    } finally {
        member.off('request', recordUpload);
    }
    const refused = await member.request.post('/documents/upload', { multipart: {
        csrf_token: await form.locator('[name=csrf_token]').inputValue(), file: unsupported,
    } });
    assert.ok(/This file type is unavailable\.|Ce type de fichier est indisponible\./.test(await refused.text()),
        'The server independently refuses the extension');
    assert.equal(await sharedRow(member, unsupported.name).count(), 0);
    await upload(member, 'Verified with check off.png');
    assert.equal(await sharedRow(member, 'Verified with check off.png').locator('a.documents-file-name').count(), 1,
        'Matching files retain their preview while the check is off');
    await setVerification('1');
    await upload(member, 'Second type fixture.pdf', { ...file, expectSuccess: false });
    assert.equal(await sharedRow(member, filename).locator('a.documents-file-name').count(), 0,
        'Switching verification on never turns a prior mismatch into a preview');
}

async function exerciseBulkActions(member, guest) {
    const names = ['Lot navigateur A.png', 'Lot navigateur B.png', 'Lot navigateur C.png'];
    const uploadForm = member.locator('#documents-upload-form');
    await member.getByText('Ajouter des fichiers', { exact: true }).click();
    await uploadForm.getByLabel('Fichier(s) à déposer').setInputFiles(names.slice(0, 2).map(name => ({
        name, mimeType: 'image/png', buffer: fixturePng,
    })));
    assert.equal(await member.locator('#documents-selected-name').textContent(), names.slice(0, 2).join(', '));

    const transfer = await member.evaluateHandle(({ bytes, names }) => {
        const data = new DataTransfer();
        for (const name of names) data.items.add(new File([new Uint8Array(bytes)], name, { type: 'image/png' }));
        return data;
    }, { bytes: [...dropPng], names });
    try {
        await member.locator('[data-documents-page]').dispatchEvent('drop', { dataTransfer: transfer });
    } finally {
        await transfer.dispose();
    }
    assert.equal(await member.locator('#documents-selected-name').textContent(), names.join(', '));
    await uploadForm.getByRole('checkbox', { name: 'Expiration', exact: true }).check();
    await uploadForm.getByRole('combobox', { name: 'Expire après' }).selectOption('week');
    await uploadForm.getByLabel('Autoriser les autres membres à supprimer ces fichiers').check();
    await submit(member, '/documents/upload', uploadForm.getByRole('button', { name: 'Déposer', exact: true }));
    await member.getByText('Fichiers déposés.', { exact: true }).waitFor();
    await openDocuments(guest, 'en');
    for (const name of names) {
        const row = sharedRow(guest, name);
        assert.match(await row.textContent(), /Expires/);
        assert.equal(await row.getByLabel('Delete ' + name, { exact: true }).count(), 1);
    }

    await member.goto(origin + '/documents?q=Lot+navigateur');
    const toolbar = member.locator('.documents-file-list > .documents-batch-actions');
    const folderList = await member.locator('.documents-shared-folders').boundingBox();
    const toolbarBox = await toolbar.boundingBox();
    const filesBox = await member.locator('.documents-file-list > .documents-list').boundingBox();
    assert.ok(toolbarBox.y - (folderList.y + folderList.height) >= 12, 'Selection is visually separated from folders');
    assert.ok(Math.abs(filesBox.y - (toolbarBox.y + toolbarBox.height)) < 1, 'Selection directly adjoins the files');
    const selectAll = await toolbar.getByLabel('Tout sélectionner', { exact: true }).boundingBox();
    const firstAction = await toolbar.getByRole('button', { name: 'Déplacer la sélection' }).boundingBox();
    assert.ok(firstAction.x - selectAll.x < 180, 'Action icons sit by the checkbox on the left');
    const boxes = member.locator('[data-document-select]');
    assert.equal(await boxes.count(), 3);
    await boxes.first().click();
    await boxes.last().click({ modifiers: ['Control'] });
    assert.deepEqual(await boxes.evaluateAll(inputs => inputs.map(input => input.checked)), [true, false, true]);
    await boxes.first().click({ modifiers: ['Shift'] });
    assert.deepEqual(await boxes.evaluateAll(inputs => inputs.map(input => input.checked)), [false, false, false]);
    await boxes.last().click({ modifiers: ['Shift'] });
    assert.deepEqual(await boxes.evaluateAll(inputs => inputs.map(input => input.checked)), [true, true, true]);

    const destination = member.getByRole('link', { name: 'Dossier de conception', exact: true });
    const folderAddress = await destination.getAttribute('href');
    const dragPost = member.waitForResponse(response => new URL(response.url()).pathname === '/documents/batch' && response.request().method() === 'POST');
    await member.locator('[data-document-drag]').first().dragTo(destination);
    assert.ok([302, 303].includes((await dragPost).status()));
    await member.getByText('Fichiers déplacés.', { exact: true }).waitFor();
    await member.goto(folderAddress);
    assert.equal(await boxes.count(), 3);
    await member.getByLabel('Tout sélectionner', { exact: true }).check();
    const [archive] = await Promise.all([
        member.waitForEvent('download'),
        member.getByRole('button', { name: 'Télécharger la sélection' }).click(),
    ]);
    assert.match(archive.suggestedFilename(), /\.zip$/u);
    const content = await readFile(await archive.path());
    assert.equal(content.subarray(0, 4).toString('hex'), '504b0304');
    for (const name of names) assert.ok(content.includes(Buffer.from(name)), name + ' belongs in the archive');

    const deleteAction = member.getByRole('button', { name: 'Supprimer la sélection' });
    const confirmation = member.getByRole('dialog', { name: 'Supprimer la sélection' });
    await deleteAction.click();
    await confirmation.getByRole('button', { name: 'Annuler', exact: true }).click();
    assert.equal(await boxes.count(), 3);
    await deleteAction.click();
    await submit(member, '/documents/batch', confirmation.getByRole('button', { name: 'Supprimer', exact: true }));
    await member.getByText('Fichiers supprimés.', { exact: true }).waitFor();
    assert.equal(await boxes.count(), 0);
}

async function run(browser, errors) {
    const admin = await login(browser, 'fixtureadmin', adminPassword, 'en', errors);
    const member = await login(browser, 'fixturepeer', 'fixture-only-peer-password', 'fr', errors);
    const guest = await login(browser, 'fixtureguest', 'fixture-only-guest-password', 'en', errors);

    assert.equal(await member.locator('#documents-sidebar-link').count(), 0, 'Documents defaults to disabled');
    assert.equal((await member.goto(origin + '/documents')).status(), 404);
    await submit(admin, '/admin/documents', (await openSettings(admin)).getByRole('button', { name: 'Enable Documents' }));

    const permanent = 'Budget fixture.png';
    const ephemeral = 'Éphémère fixture.png';
    await member.goto(origin + '/');
    await member.locator('#documents-sidebar-link').click();
    await member.getByRole('link', { name: 'Fichiers partagés' }).waitFor();
    await upload(member, permanent);
    assert.doesNotMatch(await sharedRow(member, permanent).textContent(), /Expire le/);
    await upload(member, 'Bilan.2026+prévision.png', { storedName: 'Bilan_2026_prévision.png' });
    await download(member, sharedRow(member, 'Bilan_2026_prévision.png').locator('.documents-download'), 'Bilan_2026_prévision.png');
    await upload(member, ephemeral, { ephemeral: true, memberDelete: true, fromDrop: true });
    assert.match(await sharedRow(member, ephemeral).textContent(), /Expire le/);
    await exerciseFolders(member, guest, permanent);
    await exerciseBulkActions(member, guest);

    await openDocuments(guest, 'en');
    await guest.getByRole('link', { name: 'Shared files' }).waitFor();
    await guest.getByLabel('File name').fill('Budget');
    await guest.getByLabel('File type').selectOption('images');
    await guest.getByRole('button', { name: 'Filter' }).click();
    await guest.waitForURL(/\/documents\?.*q=Budget/);
    await sharedRow(guest, permanent).waitFor();
    assert.equal(await sharedRow(guest, ephemeral).count(), 0);
    assert.equal(await sharedRow(guest, permanent).locator('summary').count(), 0);

    const shared = sharedRow(guest, permanent);
    const protectedPreview = await preview(guest, shared.locator('.documents-file-name'));
    const protectedAddress = await download(guest, shared.locator('.documents-download'), permanent);
    const anonymous = await newPage(browser, 'en', errors);
    assert.ok([302, 303, 401, 403, 404].includes((await anonymous.request.get(
        new URL(protectedAddress, origin).href, { maxRedirects: 0 },
    )).status()), 'Shared downloads require a signed-in member');
    assert.ok([302, 303, 401, 403, 404].includes((await anonymous.request.get(
        new URL(protectedPreview, origin).href, { maxRedirects: 0 },
    )).status()), 'Shared previews require a signed-in member');

    if (process.env.CAUSETTE_DOCUMENTS_PDF_FIXTURE === '1') {
        await openDocuments(member, 'fr');
        await upload(member, 'Preview fixture.pdf', { buffer: samplePdf(), mime: 'application/pdf' });
        const documentBadges = ['Preview fixture.pdf', 'Bilan_2026_prévision.png'].map(name => sharedRow(member, name).locator('.documents-kind'));
        assert.deepEqual(await Promise.all(documentBadges.map(badge => badge.textContent())), ['PDF', 'PNG']);
        assert.notEqual(...await Promise.all(documentBadges.map(badge => badge.evaluate(element => getComputedStyle(element).backgroundColor))));
        await preview(member, sharedRow(member, 'Preview fixture.pdf').locator('.documents-file-name'), 'application/pdf');
        await exerciseDocumentTypeVerification(admin, member);
    }

    await openDocuments(guest, 'en');
    const deletable = sharedRow(guest, ephemeral);
    await deletable.getByLabel('Delete ' + ephemeral, { exact: true }).click();
    const deleteAction = await deletable.locator('form').getAttribute('action');
    await submit(guest, new URL(deleteAction, origin).pathname, deletable.getByRole('button', { name: 'Delete', exact: true }));
    assert.equal(await sharedRow(guest, ephemeral).count(), 0);
    assert.equal(await sharedRow(guest, permanent).count(), 1);

    await openDocuments(member, 'fr', true);
    await member.locator('.documents-folder').filter({ hasText: privateGroup }).click();
    await member.locator('.documents-file-name').first().waitFor();
    const attachment = member.locator('.documents-file-name').first();
    const attachmentName = (await attachment.textContent()).trim();
    const attachmentPreview = await preview(member, attachment);
    const attachmentAddress = await download(member, sharedRow(member, attachmentName).locator('.documents-download'), attachmentName);
    assert.equal(await member.locator('.documents-delete-form').count(), 0, 'Group attachments are read-only here');
    const message = member.getByRole('link', { name: 'Voir le message' }).first();
    await message.click();
    await member.locator('#chat-view').waitFor();
    const originalAttachment = await member.locator('a[download]').evaluateAll((links, filename) =>
        links.find(link => link.getAttribute('download') === filename)?.href ?? null, attachmentName);
    assert.ok(originalAttachment, 'The same attachment is in the conversation timeline');

    await openDocuments(guest, 'en', true);
    assert.equal(await guest.locator('.documents-folder').filter({ hasText: privateGroup }).count(), 0);
    assert.ok([403, 404].includes((await guest.request.get(attachmentAddress, { maxRedirects: 0 })).status()),
        'Opening a group attachment requires conversation access');
    assert.ok([403, 404].includes((await guest.request.get(attachmentPreview, { maxRedirects: 0 })).status()),
        'Previewing a group attachment requires conversation access');

    let modal = await openSettings(admin);
    await submit(admin, '/admin/documents', modal.getByRole('button', { name: 'Disable and keep files' }));
    assert.equal((await member.goto(origin + '/documents')).status(), 404);
    modal = await openSettings(admin);
    await submit(admin, '/admin/documents', modal.getByRole('button', { name: 'Enable Documents' }));
    await openDocuments(member, 'fr');
    await sharedRow(member, permanent).waitFor();

    modal = await openSettings(admin);
    await modal.getByText('Permanently delete shared files', { exact: true }).click();
    await modal.getByLabel('Current password').fill(adminPassword);
    await submit(admin, '/admin/documents', modal.getByRole('button', { name: 'Disable and delete files' }));
    assert.equal((await member.goto(origin + '/documents')).status(), 404);
    assert.equal((await member.request.get(originalAttachment)).status(), 200, 'Purging Documents preserves group attachments');

    modal = await openSettings(admin);
    await submit(admin, '/admin/documents', modal.getByRole('button', { name: 'Enable Documents' }));
    await openDocuments(member, 'fr');
    assert.equal(await sharedRow(member, permanent).count(), 0);
    assert.equal((await member.request.get(protectedAddress)).status(), 404, 'Purged shared files are unavailable after re-enabling');
    modal = await openSettings(admin);
    await submit(admin, '/admin/documents', modal.getByRole('button', { name: 'Disable and keep files' }));
    assert.deepEqual(errors, [], 'Browser scripts execute without errors');
}

async function main() {
    assert.equal(process.env.CAUSETTE_DOCUMENTS_BROWSER_FIXTURE, '1', 'A disposable Documents fixture is required.');
    const browser = await chromium.launch({
        executablePath: process.env.CAUSETTE_BROWSER_EXECUTABLE || undefined,
        channel: process.env.CAUSETTE_DOCUMENTS_PDF_FIXTURE === '1' ? 'chromium' : undefined,
        args: ['--disable-background-networking', '--ignore-certificate-errors',
            '--host-resolver-rules=MAP fixture.example.test 127.0.0.1'],
    });
    try {
        await run(browser, []);
        console.log('Documents browser workflow passed in English and French.');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
