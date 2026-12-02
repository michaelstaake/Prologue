const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

async function checkThreadAppearance(page, visibleHeight) {
    const panel = page.locator('#message-thread');
    await panel.evaluate(dialog => {
        const root = document.createElement('article');
        root.textContent = 'Original message';
        dialog.querySelector('[data-thread-root]').append(root);
        const reply = document.createElement('li');
        reply.textContent = 'Selected reply';
        reply.setAttribute('aria-current', 'true');
        dialog.querySelector('[data-thread-replies]').append(reply);
        dialog.querySelector('[data-thread-form]').hidden = false;
        dialog.showModal();
    });

    const accents = new Set();
    for (const theme of ['dark', 'light', 'colorblind']) {
        await page.locator('html').evaluate((html, name) => { html.dataset.theme = name; }, theme);
        const styles = await panel.evaluate(dialog => {
            const panelStyle = getComputedStyle(dialog);
            const title = getComputedStyle(dialog.querySelector('h2'));
            const root = getComputedStyle(dialog.querySelector('article'));
            const reply = getComputedStyle(dialog.querySelector('[aria-current="true"]'));
            return {
                radius: panelStyle.borderRadius,
                surface: panelStyle.backgroundColor,
                titleColor: title.color,
                accent: `rgb(${title.getPropertyValue('--color-emerald-400').trim().split(/\s+/).join(', ')})`,
                rootBorder: root.borderInlineStartColor,
                rootBackground: root.backgroundColor,
                replyBorder: reply.borderInlineStartColor,
                replyBackground: reply.backgroundColor,
            };
        });
        assert.equal(styles.radius, '0px', `Thread panel has square corners in ${theme} mode`);
        assert.match(styles.surface, /^rgb\(/, `Thread panel is opaque in ${theme} mode`);
        assert.equal(styles.titleColor, styles.accent);
        assert.equal(styles.rootBorder, styles.accent);
        assert.equal(styles.replyBorder, styles.accent);
        assert.notEqual(styles.rootBackground, styles.replyBackground);
        accents.add(styles.accent);
    }
    assert.equal(accents.size, 3, 'Thread accents follow all three theme palettes');

    const bounds = await panel.boundingBox();
    assert.ok(bounds.y >= 0 && bounds.y + bounds.height <= visibleHeight);
    await panel.evaluate(dialog => dialog.close());
}

async function run() {
    const html = execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-dialogs',
    ], { encoding: 'utf8' });
    const browser = await chromium.launch();

    try {
        const page = await browser.newPage({
            viewport: { width: 390, height: 780 },
            isMobile: true,
            hasTouch: true,
        });
        await page.route('**/*', route => route.abort());
        await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + html);
        for (const file of ['causette.css', 'layout.css']) {
            await page.addStyleTag({ path: resolve(__dirname, '../public_html/assets/css', file) });
        }

        // A virtual keyboard can resize the visual viewport without changing the layout viewport.
        const visibleHeight = 300;
        await page.evaluate(height => document.documentElement.style.setProperty('--app-vh', height + 'px'), visibleHeight);

        const failures = [];
        for (const [id, submitId] of [
            ['create-poll-modal', 'create-poll-submit'],
            ['message-settings-modal', 'message-settings-submit'],
        ]) {
            const overlay = page.locator('#' + id);
            const dialog = overlay.locator('[role=dialog]');
            await overlay.evaluate(element => {
                element.classList.remove('hidden');
                element.removeAttribute('aria-hidden');
            });
            const bounds = await dialog.boundingBox();
            if (bounds.y < 0 || bounds.y + bounds.height > visibleHeight) {
                failures.push(id + ' extends outside the visible viewport');
            }

            const submit = dialog.locator('#' + submitId);
            await submit.scrollIntoViewIfNeeded();
            const button = await submit.boundingBox();
            if (button.y < 0 || button.y + button.height > visibleHeight) {
                failures.push(id + ' submit is unreachable by scrolling inside the dialog');
            }
            await overlay.evaluate(element => element.classList.add('hidden'));
        }
        assert.deepEqual(failures, []);
        await checkThreadAppearance(page, visibleHeight);
    } finally {
        await browser.close();
    }
    console.log('Mobile chat dialogs fit the reduced viewport and thread accents follow the active theme.');
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
