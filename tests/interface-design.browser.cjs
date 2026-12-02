const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette-design.test';
const mount = '/mount';
const chatPath = `${mount}/c/1000-0000-0000-0001`;
const secondChatPath = `${mount}/c/1000-0000-0000-0002`;
const publicRoot = resolve(__dirname, '../public_html');

function render(style, view) {
    return execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-interface', ...(style ? [style] : []),
        ...(view ? [view] : []),
    ], { encoding: 'utf8' });
}

function serveHtml(route, body) {
    const nonce = body.match(/nonce="([^"]+)"/)[1];
    return route.fulfill({ contentType: 'text/html; charset=utf-8', body, headers: {
        'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
    } });
}

async function open(page, html, fragment) {
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || !url.pathname.startsWith(`${mount}/`)) return route.abort();
        if (url.pathname === chatPath || url.pathname === secondChatPath) return serveHtml(route, url.pathname === chatPath ? html : fragment);
        if (/^\/mount\/(assets|fonts)\//.test(url.pathname)) {
            const file = resolve(publicRoot, `.${url.pathname.slice(mount.length)}`);
            if (existsSync(file)) return route.fulfill({ path: file });
        }
        if (url.pathname.endsWith('/draft')) return route.fulfill({ json: { text: '', revision: 0 } });
        if (url.pathname === `${mount}/api/chats`) return route.fulfill({ json: { chats: [
            { id: 101, chat_number: '1000000000000001', chat_title: 'Weekend at the coast', type: 'group', unread_count: 0, last_message: 'I’ll bring the prints when we meet next week.' },
            { id: 102, chat_number: '1000000000000002', chat_title: 'Reading group', type: 'group', unread_count: 2, last_message: 'Next meeting on Thursday.' },
            { id: 103, chat_number: '1000000000000003', chat_title: 'Family recipes', type: 'group', unread_count: 0, last_message: 'Let’s try it with pears.' },
        ] } });
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    await page.goto(origin + chatPath);
    await page.locator('#chat-sidebar-list [data-sidebar-chat-number]').first().waitFor({ state: 'attached' });
}

async function checkSettings(page) {
    const settingsPath = `${mount}/settings`;
    const savedStyles = [];
    const pages = { classic: render('classic', 'settings-admin'), modern: render('modern', 'settings-admin') };
    assert.ok(!render('modern', 'settings-member').includes('id="cp-interface-modal"'), 'The site setting is available only in the administrator view');
    await page.route(url => url.pathname === settingsPath, (route) => serveHtml(route, pages[savedStyles.at(-1) ?? 'classic']));
    await page.route(url => url.pathname === `${mount}/admin/interface`, async (route) => {
        const values = new URLSearchParams(route.request().postData());
        assert.equal(route.request().method(), 'POST');
        assert.equal(values.get('csrf_token'), 'view-fixture');
        savedStyles.push(values.get('interface_style'));
        await serveHtml(route, pages[savedStyles.at(-1)]);
    });
    await page.goto(origin + settingsPath);
    const launcher = page.locator('[data-modal-open="cp-interface-modal"]');
    const selector = page.locator('#interface-style');
    await launcher.focus();
    await launcher.press('Enter');
    await page.waitForFunction(() => document.activeElement?.id === 'interface-style');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    assert.ok(await page.locator('#cp-interface-modal button[aria-label]').evaluate(button => button === document.activeElement));
    await page.keyboard.press('Escape');
    assert.equal(await selector.isVisible(), false);
    assert.ok(await launcher.evaluate(button => button === document.activeElement));
    for (const [before, after] of [['classic', 'modern'], ['modern', 'classic']]) {
        await launcher.click();
        assert.equal(await selector.inputValue(), before);
        await selector.selectOption(after);
        await Promise.all([
            page.waitForNavigation(),
            page.locator('#cp-interface-modal button[type="submit"]').click(),
        ]);
        assert.equal(await page.locator('link[href*="interface-modern.css"]').count(), after === 'modern' ? 1 : 0);
    }
    assert.deepEqual(savedStyles, ['modern', 'classic']);
}

async function checkMobile(page, width, screenshots) {
    const composer = page.locator('#message-composer-controls');
    const fields = await composer.evaluate(element => [...element.children].map(child => {
        const { x, y, width, height } = child.getBoundingClientRect();
        return { x, y, width, height };
    }));
    assert.ok(fields.length >= 3);
    assert.equal(new Set(fields.map(field => field.y)).size, 1, 'Composer stays on one row');
    assert.ok(fields.every(field => field.width >= 44 && field.height >= 44 && field.x + field.width <= width));
    assert.ok(fields.at(-2).width >= 128, 'The message input keeps usable writing space');
    assert.equal(await page.locator('#message-input').evaluate(node => getComputedStyle(node).fontSize), '16px');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);

    const topBar = page.locator('#mobile-top-bar');
    assert.ok((await topBar.boundingBox()).height <= 56, 'Navigation leaves room for messages');
    const toggle = page.locator('#sidebar-toggle-mobile');
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
    const sidebar = page.locator('#app-sidebar');
    assert.ok((await sidebar.boundingBox()).width >= width * 0.9);
    if (screenshots && width === 390) await page.screenshot({ path: resolve(screenshots, 'mobile-conversations.png') });
    await page.locator('#sidebar-close-mobile').click();
    assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'sidebar-toggle-mobile');

    const menuToggle = page.locator('#chat-header-menu-toggle');
    await menuToggle.click();
    assert.equal(await menuToggle.getAttribute('aria-expanded'), 'true');
    await menuToggle.click();

    // The layout viewport can retain its original size while the keyboard reduces the visual viewport.
    await page.evaluate(() => document.documentElement.style.setProperty('--app-vh', '300px'));
    const send = await composer.locator('button[type="submit"]').boundingBox();
    assert.ok(send.y + send.height <= 300, 'Send remains above the on-screen keyboard');
    const attachments = page.locator('#attachments-drawer');
    await page.locator('#attachments-toggle').click();
    assert.ok(await attachments.isVisible());
    const attachmentPicker = await page.locator('#attachments-select-button').boundingBox();
    assert.ok(attachmentPicker.y >= 0 && attachmentPicker.y + attachmentPicker.height <= 300);
    await page.locator('#attachments-toggle').click();
}

async function run() {
    const modern = render('modern');
    const fragment = render('modern', 'fragment');
    assert.ok(/<link rel="stylesheet" href="\/mount\/assets\/css\/interface-modern\.css\?v=[a-f0-9]+">/.test(modern), 'Modern has a mounted and versioned stylesheet');
    assert.ok(!fragment.includes('interface-modern.css'), 'The conversation fragment reuses the loaded stylesheet');
    for (const style of [undefined, 'classic', 'invalid']) {
        assert.doesNotMatch(render(style), /interface-modern\.css/);
    }

    const browser = await chromium.launch({ args: ['--disable-background-networking'] });
    const screenshots = process.env.CAUSETTE_INTERFACE_SCREENSHOTS;
    try {
        for (const width of [320, 390, 430]) {
            const page = await browser.newPage({ timezoneId: 'UTC', viewport: { width, height: 760 }, isMobile: true, hasTouch: true });
            page.setDefaultTimeout(5000);
            await open(page, modern, fragment);
            if (screenshots && width === 390) await page.screenshot({ path: resolve(screenshots, 'mobile.png') });
            await checkMobile(page, width, screenshots);
            await page.close();
        }
        const page = await browser.newPage({ timezoneId: 'UTC', viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce' });
        await open(page, modern, fragment);
        const header = page.locator('.chat-view-header');
        assert.equal(await header.evaluate(node => getComputedStyle(node).fontWeight), '650');
        assert.equal(await page.locator('#sidebar-close-mobile').isVisible(), false);
        assert.equal(await page.locator('.message-send-icon').isVisible(), false);
        await page.locator(`[data-sidebar-chat-number="1000000000000002"]`).click();
        await page.waitForFunction(() => document.getElementById('chat-title')?.textContent === 'Reading group');
        assert.equal(new URL(page.url()).pathname, secondChatPath);
        assert.equal(await page.locator('link[href*="interface-modern.css"]').count(), 1);
        const surfaces = new Set();
        for (const theme of ['dark', 'light', 'colorblind']) {
            await page.locator('html').evaluate((node, value) => {
                node.dataset.themePreference = value;
                window.dispatchEvent(new Event('causette:theme-preference'));
            }, theme);
            surfaces.add(await page.locator('#message-form button[type="submit"]').evaluate(node => getComputedStyle(node).backgroundColor));
            if (theme === 'light') {
                assert.equal(await page.locator('#app-brand').evaluate(node => getComputedStyle(node).color), 'rgb(15, 23, 42)');
            }
            if (screenshots && theme !== 'colorblind') await page.screenshot({ path: resolve(screenshots, `desktop-${theme}.png`) });
        }
        assert.equal(surfaces.size, 3, 'Modern primary action follows the three theme palettes');
        await page.setViewportSize({ width: 390, height: 760 });
        await checkSettings(page);
    } finally {
        await browser.close();
    }
    console.log('The optional interface fits mobile and desktop, including a reduced visual viewport.');
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
