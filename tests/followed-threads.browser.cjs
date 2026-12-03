const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const origin = 'https://fixture.example.test:9443';
const mountedPath = process.env.CAUSETTE_FOLLOWED_THREADS_MOUNTED === '1' ? '/community' : '';
const chat = mountedPath + '/c/1010-2020-3030-4040';
const list = mountedPath + '/followed-threads';
const preview = '<mark>Thé</mark> & https://example.test/tea';

async function exercise(browser, profile) {
    const context = await browser.newContext({
        viewport: { width: profile.mobile ? 360 : 1280, height: 720 },
        hasTouch: profile.mobile,
        isMobile: profile.mobile,
        locale: profile.locale,
        ignoreHTTPSErrors: true,
        serviceWorkers: 'block',
    });
    await context.route('**/*', route =>
        new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    const errors = [];
    const resourceErrors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('requestfailed', request => resourceErrors.push([new URL(request.url()).pathname, request.failure()?.errorText]));
    page.on('response', response => {
        if (response.status() >= 400) resourceErrors.push([new URL(response.url()).pathname, response.status()]);
    });
    try {
        await page.goto(origin + mountedPath + '/login?lang=' + profile.locale.slice(0, 2));
        await page.locator('input[name=identifier]').fill(profile.username);
        await page.locator('input[name=password]').fill(profile.password);
        await page.locator('form:has(input[name=identifier]) button[type=submit]').click();
        await page.waitForURL(url => url.pathname !== mountedPath + '/login');

        const sidebarLink = page.getByRole('link', { name: profile.heading, exact: true });
        const openList = async () => {
            if (profile.mobile) {
                const toggle = page.locator('#sidebar-toggle-mobile');
                await page.locator('#sidebar-toggle-mobile[data-bound="1"]').waitFor();
                if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click();
                await page.locator('#sidebar-toggle-mobile[aria-expanded="true"]').waitFor();
            }
            await sidebarLink.click();
            await page.getByRole('heading', { name: profile.heading, exact: true }).waitFor();
        };
        await openList();
        await page.getByText(profile.empty, { exact: true }).waitFor();

        await page.goto(origin + chat + '?thread=50');
        const dialog = page.locator('#message-thread');
        const follow = dialog.locator('[data-thread-follow]');
        await follow.click();
        await dialog.locator('[data-thread-follow][aria-pressed=true]').waitFor();
        await dialog.locator('[data-thread-close]').click();
        await openList();

        const thread = page.getByRole('link').filter({ hasText: preview });
        await thread.waitFor();
        assert.equal(await thread.locator('mark').count(), 0);
        assert.equal(new URL(await thread.getAttribute('href'), origin).pathname, chat);
        assert.equal(new URL(await thread.getAttribute('href'), origin).search, '?thread=50');
        if (profile.mobile) {
            await thread.tap();
        } else {
            await thread.focus();
            await page.keyboard.press('Enter');
        }
        await dialog.locator('[data-thread-follow][aria-pressed=true]').waitFor();
        await dialog.locator('[data-thread-root]').getByText(preview, { exact: false }).waitFor();

        await follow.click();
        await dialog.locator('[data-thread-follow][aria-pressed=false]').waitFor();
        await page.goBack();
        await page.waitForURL(origin + list);
        await page.getByText(profile.empty, { exact: true }).waitFor();
        if (!profile.mobile) {
            await page.goto(origin + chat + '?thread=50');
            const form = dialog.locator('[data-thread-form]');
            await form.locator('textarea').fill('Reply to edit');
            await form.getByRole('button', { name: 'Send', exact: true }).click();
            const entry = dialog.locator('[data-thread-reply]').filter({ hasText: 'Reply to edit' });
            await entry.getByRole('button', { name: 'Edit', exact: true }).click();
            const editor = entry.getByRole('form', { name: 'Edit reply' });
            await editor.getByRole('textbox').fill('Edited reply <b>in plain text</b>');
            await editor.getByRole('button', { name: 'Save', exact: true }).click();
            const edited = dialog.locator('[data-thread-reply]').filter({ hasText: 'Edited reply <b>in plain text</b>' });
            await edited.getByText('(edited)', { exact: false }).waitFor();
            assert.equal(await edited.locator('b').count(), 0);
            const replyId = await edited.getAttribute('data-thread-reply');
            await page.reload();
            await edited.getByRole('button', { name: 'Delete', exact: true }).click();
            const confirmation = edited.getByRole('form', { name: 'Delete this reply?' });
            await confirmation.getByRole('button', { name: 'Delete', exact: true }).click();
            await edited.waitFor({ state: 'detached' });
            await page.reload();
            await dialog.locator('[data-thread-follow]').waitFor();
            assert.equal(await edited.count(), 0);
            const deleted = await page.request.get(origin + mountedPath + '/api/threads/50?reply=' + replyId);
            assert.equal(deleted.status(), 404);
            await page.goto(origin + chat + '?thread=50&reply=' + replyId);
            await dialog.locator('[data-thread-follow]').waitFor();
            await dialog.locator('[data-thread-root]').getByText(preview, { exact: false }).waitFor();
            assert.equal(await edited.count(), 0);
            console.log('The desktop reply was edited, reloaded and deleted through authenticated browser controls.');
        }
        assert.deepEqual(errors, []);
    } catch (error) {
        const sidebar = page.locator('a[href$="/followed-threads"]').first();
        console.error({
            path: new URL(page.url()).pathname,
            language: await page.locator('html').getAttribute('lang'),
            headings: await page.getByRole('heading').allTextContents(),
            sidebarLink: await sidebar.count() ? (await sidebar.textContent()).trim() : 'missing',
            mobileToggle: await page.locator('#sidebar-toggle-mobile').count()
                ? await page.locator('#sidebar-toggle-mobile').getAttribute('aria-expanded') : 'missing',
            errors,
            resourceErrors,
        });
        throw error;
    } finally {
        await context.close();
    }
}

async function run() {
    const browser = await chromium.launch();
    try {
        await exercise(browser, {
            locale: 'en-US', username: 'fixtureadmin', password: 'fixture-only-password',
            heading: 'Followed threads', empty: "You aren't following any threads.", mobile: false,
        });
        await exercise(browser, {
            locale: 'fr-FR', username: 'fixturepeer', password: 'fixture-only-peer-password',
            heading: 'Fils suivis', empty: 'Vous ne suivez aucun fil.', mobile: true,
        });
    } finally {
        await browser.close();
    }
    console.log('The desktop and mobile list opens and unfollows threads; a desktop reply can be edited and deleted.');
}

if (process.env.CAUSETTE_FOLLOWED_THREADS_BROWSER_FIXTURE !== '1') {
    throw new Error('Run only against the disposable followed-threads browser fixture.');
}
run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
