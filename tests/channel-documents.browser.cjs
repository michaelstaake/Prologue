const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette.test';
const conversation = '/mount/c/1000-0000-0000-0001';
const endpoint = '/mount/api/chat/101/documents';

async function run() {
    const html = execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-channel-dialogs',
    ], { encoding: 'utf8' });
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 350, height: 650 }, isMobile: true, hasTouch: true });
        const requests = [];
        let failFirst = true;
        await page.route('**/*', (route) => {
            const url = new URL(route.request().url());
            if (url.origin !== origin) return route.abort();
            if (url.pathname === conversation) {
                const body = url.searchParams.has('msg')
                    ? '<h1>Older message</h1>' : '<meta name="viewport" content="width=device-width, initial-scale=1">' + html;
                return route.fulfill({ contentType: 'text/html; charset=utf-8', body });
            }
            if (url.pathname !== endpoint) return route.abort();
            const before = url.searchParams.get('before');
            requests.push(before);
            if (failFirst) {
                failFirst = false;
                return route.fulfill({ status: 503, json: {} });
            }
            const json = before === '51'
                ? { count: null, documents: [{ message_id: 17, name: 'Older document.pdf' }], next_before: null }
                : { count: 15, documents: [{ message_id: 86, name: 'Résumé <strong>.pdf' }], next_before: 51 };
            return route.fulfill({ json });
        });
        await page.goto(origin + conversation);
        for (const file of ['causette.css', 'layout.css']) {
            await page.addStyleTag({ path: resolve(__dirname, '../public_html/assets/css', file) });
        }
        await page.addScriptTag({ path: resolve(__dirname, '../public_html/assets/js/chat.js') });
        await page.evaluate(() => bindChannelDialogs(document.getElementById('chat-view')));

        const membersButton = page.getByRole('button', { name: 'Membres (1)' });
        const documentsButton = page.getByRole('button', { name: 'Documents (14)' });
        const members = page.getByRole('dialog', { name: 'Membres' });
        assert.equal(await page.locator('#group-members').isVisible(), false);
        assert.ok((await membersButton.boundingBox()).x < (await documentsButton.boundingBox()).x);

        await membersButton.click();
        await members.getByRole('link', { name: 'fixture' }).waitFor();
        await page.keyboard.press('Escape');
        await members.waitFor({ state: 'hidden' });
        assert.equal(await membersButton.evaluate(button => button === document.activeElement), true);
        assert.deepEqual(requests, [], 'The channel document list loads only on demand.');

        await documentsButton.click();
        const documents = page.getByRole('dialog', { name: 'Documents', exact: true });
        await documents.getByText('Impossible de charger les documents du canal.').waitFor();
        await documents.getByRole('button', { name: 'Réessayer' }).click();
        const escaped = documents.getByRole('link', { name: 'Résumé <strong>.pdf' });
        await escaped.waitFor();
        assert.equal(await escaped.locator('strong').count(), 0);
        assert.equal(await page.locator('[aria-controls="channel-documents-dialog"]').getAttribute('aria-label'), 'Documents (15)');
        await documents.getByRole('button', { name: 'Afficher plus de documents' }).click();
        const older = documents.getByRole('link', { name: 'Older document.pdf' });
        assert.equal(await older.getAttribute('href'), conversation + '?msg=17');
        assert.deepEqual(requests, [null, null, '51']);
        await older.click();
        await page.waitForURL(origin + conversation + '?msg=17');
        await page.getByRole('heading', { name: 'Older message' }).waitFor();
    } finally {
        await browser.close();
    }
    console.log('The mobile channel dialogs show counts, load documents on demand and open the mounted message link.');
}

run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
