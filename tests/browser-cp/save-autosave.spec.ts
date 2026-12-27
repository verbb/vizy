import { expect, test } from '@playwright/test';
import fs from 'node:fs';

const fixture = JSON.parse(fs.readFileSync('.cache/verbb-tests/browser.json', 'utf8'));

for (const shortcut of [false, true]) {
    test(`${shortcut ? 'Save shortcut with newer edits' : 'Save button'} waits for an autosave that has already committed`, async ({ page }) => {
        await page.goto('/index.php?p=admin/login');
        await page.getByRole('textbox', { name: 'Username or Email' }).fill('admin');
        await page.getByRole('textbox', { name: 'Password', exact: true }).fill('testing-only-password');
        await Promise.all([
            page.waitForURL((url) => url.searchParams.get('p') !== 'admin/login'),
            page.getByRole('button', { name: 'Sign in', exact: true }).click(),
        ]);
        await page.goto(process.env.VIZY_SAVE_RACE_EDIT_PATH ?? fixture.freshAuthoring.editPath);
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));
        const prose = page.locator('vizy-editor').first().locator('.ProseMirror').first();
        await expect(prose).toBeVisible();
        // Let PHP commit the draft while delaying only its acknowledgement.
        let release!: () => void;
        const held = new Promise<void>((resolve) => { release = resolve; });
        let committed!: () => void;
        const saved = new Promise<void>((resolve) => { committed = resolve; });
        await page.route('**/*', async (route) => {
            const request = route.request();
            if (!decodeURIComponent(request.url()).includes('elements/save-draft')) return route.continue();
            const response = await route.fetch();
            expect(response.status()).toBe(200);
            committed();
            await held;
            await route.fulfill({ response });
        });
        const marker = `Save race ${Date.now()}`;
        await prose.locator('p').last().click();
        await page.keyboard.press('End');
        await page.keyboard.type(marker);
        await Promise.race([saved, new Promise((_, reject) => setTimeout(() => reject(new Error('No autosave committed')), 15000))]);
        const published = page.waitForResponse((response) => /elements\/(save|apply-draft)/.test(decodeURIComponent(response.url())) && !response.url().includes('save-draft') && response.request().method() === 'POST');
        const navigated = page.waitForEvent('framenavigated', { predicate: (frame) => frame === page.mainFrame() });
        const later = ' — typed while autosave was pending';
        try {
            if (shortcut) {
                await page.keyboard.type(later);
                // A second native check must already be waiting behind the held
                // autosave. Publication must not release it while still saving.
                await expect.poll(() => page.locator('vizy-editor').first().evaluate((field) => {
                    const editor = (window as any).$(field.closest('form')).data('elementEditor');
                    return editor.queue.jobs.length;
                })).toBeGreaterThan(0);
                await page.keyboard.press('ControlOrMeta+s');
            } else {
                await page.getByRole('button', { name: 'Save', exact: true }).click({ noWaitAfter: true });
            }
        } finally {
            release();
        }
        expect((await published).status()).toBeLessThan(400);
        await navigated;
        await page.waitForLoadState('domcontentloaded');
        await expect(page.locator('body')).not.toContainText('This Vizy content changed after it was opened');
        await page.goto(process.env.VIZY_SAVE_RACE_EDIT_PATH ?? fixture.freshAuthoring.editPath);
        await expect(prose).toContainText(shortcut ? marker + later : marker);
        expect(errors).toEqual([]);
    });
}

/** Whether a request fully saves the entry. Slideouts namespace the action in the body. */
function isFullSave(request: import('@playwright/test').Request): boolean {
    if (request.method() !== 'POST') return false;
    const action = [...new URLSearchParams(request.postData() ?? '')].filter(([name]) => /(^|\[)action\]?$/.test(name)).at(-1)?.[1];
    const url = decodeURIComponent(request.url());
    return /elements\/(save(?!-draft)|apply-draft)/.test(url)
        || (/^elements\/(save|apply-draft)$/.test(action ?? '') && !/actions\/|elements\//.test(url));
}

// Craft saves each of these through a different handler.
for (const route of ['Save button', 'Save shortcut', 'autosave', 'slideout button', 'slideout shortcut', 'Live Preview shortcut'] as const) {
    test(`${route} keeps a Block that was cut and pasted while its fields are loading`, async ({ page }) => {
        await page.goto('/index.php?p=admin/login');
        await page.getByRole('textbox', { name: 'Username or Email' }).fill('admin');
        await page.getByRole('textbox', { name: 'Password', exact: true }).fill('testing-only-password');
        await Promise.all([
            page.waitForURL((url) => url.searchParams.get('p') !== 'admin/login'),
            page.getByRole('button', { name: 'Sign in', exact: true }).click(),
        ]);
        const headings = (editor: import('@playwright/test').Locator) => editor.evaluate((element, placement) => (element as any).editor.getJSON().content
            .filter((node: any) => node.type === 'vizyBlock')
            .map((node: any) => String(node.attrs.fieldSlots[placement])).sort(), fixture.headingPlacement);
        const open = async () => {
            await page.goto(fixture.editPath);
            await expect(page.locator('#main-form vizy-editor .ProseMirror').first()).toBeVisible();
            return page.locator('#main-form vizy-editor').first();
        };
        let root = await open();
        const before = await headings(root);
        expect(before.length).toBeGreaterThan(0);
        const slideout = page.locator('form.slideout');
        const preview = page.locator('form.lp-editor-container');
        if (route.startsWith('slideout')) {
            await page.goto('/index.php?p=admin/entries');
            await page.evaluate(({ elementId, siteId }) => {
                (window as any).Craft.createElementEditor('craft\\elements\\Entry', { elementId, siteId });
            }, { elementId: fixture.entryId, siteId: fixture.siteId });
            root = slideout.locator('vizy-editor').first();
        } else if (route.startsWith('Live Preview')) {
            await page.evaluate(() => {
                (window as any).$('#main-form').data('elementEditor').openPreview();
            });
            root = preview.locator('vizy-editor').first();
        }
        await expect(root.locator('.ProseMirror').first()).toBeVisible();
        expect(await headings(root)).toEqual(before);

        // Hold the pasted Block's fields, and note any save made without waiting for them.
        let release!: () => void;
        const held = new Promise<void>((resolve) => { release = resolve; });
        let released = false;
        let requested = false;
        const early: string[] = [];
        await page.route('**/*', async (route) => {
            const request = route.request();
            const url = decodeURIComponent(request.url());
            if (request.method() === 'POST' && !released) {
                if (isFullSave(request)) early.push(url);
                if (url.includes('field-layout/render-batch')) {
                    requested = true;
                    await held;
                }
            }
            await route.continue();
        });
        const heading = await root.evaluate((element, placement) => {
            const editor = (element as any).editor;
            const clipboard = new DataTransfer();
            const dispatch = (type: string) => {
                const event = new Event(type, { bubbles: true, cancelable: true });
                Object.defineProperty(event, 'clipboardData', { value: clipboard });
                editor.view.dom.dispatchEvent(event);
            };
            let position = -1;
            editor.state.doc.descendants((node: any, pos: number) => {
                if (position < 0 && node.type.name === 'vizyBlock') position = pos;
            });
            editor.commands.setNodeSelection(position);
            const heading = String(editor.state.doc.nodeAt(position).attrs.fieldSlots[placement]);
            dispatch('cut');
            // The end of the first paragraph, because pasting over a selected Block replaces it.
            editor.commands.setTextSelection(editor.state.doc.firstChild.nodeSize - 1);
            dispatch('paste');
            return heading;
        }, fixture.headingPlacement);
        expect(await headings(root)).toHaveLength(before.length - 1);
        await expect.poll(() => requested).toBe(true);

        if (route === 'autosave') {
            // The draft saved meanwhile hasn't got the Block, so Craft must save it again.
            await page.waitForResponse((response) => decodeURIComponent(response.url()).includes('elements/save-draft'));
            const saved = page.waitForResponse((response) => decodeURIComponent(response.url()).includes('elements/save-draft')
                && decodeURIComponent((response.request().postData() ?? '').replaceAll('+', ' ')).includes(heading));
            released = true;
            release();
            expect((await saved).status()).toBe(200);
        } else {
            const saved = page.waitForResponse((response) => isFullSave(response.request()));
            if (route.endsWith('shortcut')) {
                await page.keyboard.press('ControlOrMeta+s');
            } else {
                await (route === 'slideout button' ? slideout : page.locator('#header'))
                    .getByRole('button', { name: 'Save', exact: true }).click({ noWaitAfter: true });
            }
            await page.waitForTimeout(1_500);
            expect(early).toEqual([]);
            // Craft then closes the slideout, or loads another page. Opening the entry before that would be aborted.
            const finished = route.startsWith('slideout')
                ? expect(slideout).toBeHidden({ timeout: 30_000 })
                : page.waitForEvent('framenavigated', { predicate: (frame) => frame === page.mainFrame() });
            released = true;
            release();
            expect((await saved).status()).toBeLessThan(400);
            await finished;
            await page.waitForLoadState('load');
        }
        await page.unroute('**/*');
        expect(await headings(await open())).toEqual(before);
    });
}
