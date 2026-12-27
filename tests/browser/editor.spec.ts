import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '../..');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'src/web/assets/field/dist/manifest.json'), 'utf8'));
const bundle = path.join(root, 'src/web/assets/field/dist', manifest['field/src/ts/vizy.ts'].file);

/** Leaf vizyBlock — nesting lives in Hosted fieldSlots, not TipTap children. */
const leafBlock = (blockUid: string, fieldSlots: Record<string, unknown> = {}) => ({
    type: 'vizyBlock',
    attrs: { blockUid, blockTypeUid: 'type', enabled: true, fieldSlots },
    content: [],
});

const editorManifest = {
    manifestVersion: 1,
    uid: 'request',
    revision: '1:test',
    hash: 'test',
    registryRevision: 'registry',
    schemaRevision: 'test',
    enabledNodes: ['doc', 'text', 'paragraph', 'vizyBlock'],
    enabledMarks: ['bold', 'italic'],
    internalNodes: ['doc', 'text', 'vizyBlock'],
    modules: [
        'vizy/core/node/doc',
        'vizy/core/node/text',
        'vizy/core/node/paragraph',
        'vizy/core/node/vizyBlock',
        'vizy/core/mark/bold',
        'vizy/core/mark/italic',
    ],
    field: {
        fieldUid: 'field',
        rootContentType: 'rich',
        blockTypePickerGroups: [],
        allowedBlockTypeUids: ['type'],
        insertableBlockTypeUids: ['type'],
        minBlocks: null,
        maxBlocks: null,
    },
    blockTypes: {
        type: {
            uid: 'type',
            name: 'Type',
            handle: 'type',
            fieldLayoutUid: 'layout',
            fieldLayoutHash: 'hash',
            fieldSlotKinds: { 'placement-nested': 'hosted' },
        },
    },
    insertionItems: [
        {
            id: 'block:type',
            kind: 'block',
            blockTypeUid: 'type',
            label: 'Type',
            description: null,
            icon: null,
            group: 'Blocks',
            keywords: ['type'],
            aliases: [],
            order: 0,
            surfaces: ['slash', 'inline', 'empty', 'browse', 'keyboard'],
            requiresInput: false,
        },
        {
            id: 'node:vizy:paragraph',
            kind: 'node',
            nodeName: 'paragraph',
            label: 'Paragraph',
            description: null,
            icon: null,
            group: 'Text',
            keywords: ['paragraph'],
            aliases: [],
            order: 0,
            surfaces: ['slash', 'inline', 'empty', 'browse', 'keyboard'],
            requiresInput: false,
        },
    ],
};

/** Fulfilled by a route rather than served, but an https origin all the same. */
const HARNESS_URL = 'https://vizy-harness.test/';

async function mount(
    page: import('@playwright/test').Page,
    document: unknown,
    options: {
        disableIntersectionObserver?: boolean;
        /** Default true — Blocks with FieldLayouts must not inject failure chrome into ProseMirror queries. */
        layoutSuccess?: boolean;
        initialFieldLayouts?: unknown[];
        finalization?: unknown;
        manifest?: typeof editorManifest;
        contentDirection?: 'ltr' | 'rtl';
    } = {},
) {
    const layoutSuccess = options.layoutSuccess !== false;
    // Served from an https origin instead of page.setContent(), because
    // about:blank is not a secure context and therefore has no crypto.subtle.
    // The Block hash the FieldLayout loader computes before every request needs
    // it, so on about:blank every render silently threw before reaching the
    // network — which made "zero layout requests" pass no matter what the
    // editor did.
    await page.route(`${HARNESS_URL}**`, (route) => route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><html><body><form><vizy-editor id="editor"><input data-vizy-document type="hidden" name="fields[body]"></vizy-editor></form></body></html>',
    }));
    await page.route(`${HARNESS_URL}assets/**`, (route) => {
        const filename = path.basename(new URL(route.request().url()).pathname);
        return route.fulfill({
            path: path.join(root, 'src/web/assets/field/dist/assets', filename),
        });
    });
    await page.goto(HARNESS_URL);
    await page.evaluate(({ disableIntersectionObserver, layoutSuccess }) => {
        (window as any).__layoutRequests = 0;
        // Requests are batched, so the count of HTTP calls no longer reflects
        // how many Blocks were rendered. Track both.
        (window as any).__layoutBlocks = 0;
        if (disableIntersectionObserver) {
            // Isolate policy-driven eager mounts from viewport-driven mounts.
            (window as any).IntersectionObserver = class {
                observe() {}
                unobserve() {}
                disconnect() {}
            };
        }
        (window as any).Craft = {
            t: (_category: string, message: string) => message,
            sendActionRequest: (_method: string, _action: string, config?: { data?: { items?: unknown[] } }) => {
                (window as any).__layoutRequests++;
                (window as any).__layoutBlocks += config?.data?.items?.length ?? 1;
                if (layoutSuccess) {
                    const items = (config?.data?.items ?? []) as any[];
                    return Promise.resolve({
                        data: {
                            results: items.map((item) => ({
                                ok: true,
                                html: '<div></div>',
                                fields: [],
                                fieldLayoutUid: 'layout',
                                fieldLayoutHash: 'hash',
                                hostNamespace: `vizyHost[${item.block.attrs.blockUid}]`,
                                headHtml: '',
                                bodyHtml: '',
                                blockUid: item.block.attrs.blockUid,
                                blockTypeUid: 'type',
                                blockHash: item.blockHash,
                                documentRevision: item.documentRevision,
                                requestId: item.requestId,
                                tabLabels: [],
                            })),
                        },
                    });
                }
                return Promise.reject(new Error('unexpected'));
            },
            appendHeadHtml() {},
            appendBodyHtml() {},
            initUiElements() {},
        };
    }, { ...options, layoutSuccess });
    await page.addScriptTag({
        url: `${HARNESS_URL}assets/${path.basename(bundle)}`,
        type: 'module',
    });
    await expect.poll(() => page.evaluate(() => Boolean((window as any).Craft?.Vizy?.bootstrapEditor))).toBe(true);
    // `vizy.ts` publishes the queue before its failure-isolated editor-runtime
    // import resolves. Wait for the real custom element, not just the queue API.
    await expect.poll(() => page.evaluate(() => Boolean(customElements.get('vizy-editor')))).toBe(true);
    await page.evaluate(({ document, manifest, initialFieldLayouts, finalization, contentDirection }) => {
        (window as any).Craft.Vizy.bootstrapEditor('editor', {
            document,
            manifest,
            editorContextToken: 'test',
            initialFieldLayouts,
            finalization,
            contentDirection,
        });
    }, {
        document,
        manifest: options.manifest ?? editorManifest,
        initialFieldLayouts: options.initialFieldLayouts,
        finalization: options.finalization,
        contentDirection: options.contentDirection,
    });
    await expect(page.locator('.ProseMirror')).toBeVisible();
}

/**
 * Pasted Blocks are inserted once their fields have rendered, so a save can't
 * include them first. Wait for that instead of reading the document straight after.
 */
async function waitForPastedBlock(page: import('@playwright/test').Page, sourceUid: string) {
    await expect.poll(() => page.evaluate((uid) => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        return (editor.getJSON().content ?? [])
            .some((node: any) => node.type === 'vizyBlock' && node.attrs.blockUid !== uid);
    }, sourceUid)).toBe(true);
}

test('preserves embedded CKEditor markup through canonical JSON instead of legacy HTML mutation', async ({ page }) => {
    const ckeditor = '<p><strong>Bold text</strong> and <em>italic text</em>.</p>';
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [leafBlock('ckeditor-block', { 'placement-ckeditor': ckeditor })],
    });

    const result = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        const original = editor.getJSON();
        const html = editor.getHTML();

        editor.commands.setContent(original);
        const jsonRoundTrip = editor.getJSON();

        // Block fieldSlots are intentionally JSON-only; HTML cannot carry an
        // opaque Craft field payload back through TipTap's parser.
        editor.commands.setContent(html);
        const htmlRoundTrip = editor.getJSON();

        return {
            legacyConfigPresent: Object.prototype.hasOwnProperty.call((window as any).Craft.Vizy, 'Config'),
            original,
            jsonRoundTrip,
            html,
            htmlRoundTrip,
        };
    });

    expect(result.legacyConfigPresent).toBe(false);
    expect(result.jsonRoundTrip).toEqual(result.original);
    expect(result.original.content[0].attrs.fieldSlots['placement-ckeditor']).toBe(ckeditor);
    expect(result.html).not.toContain('Bold text');
    expect(result.htmlRoundTrip.content ?? []).not.toContainEqual(expect.objectContaining({ type: 'vizyBlock' }));
});

test('applies each editor’s Enabled Link Settings and preserves hidden attributes', async ({ page }) => {
    const linkManifest = {
        ...editorManifest,
        enabledMarks: [...editorManifest.enabledMarks, 'link'],
        modules: [...editorManifest.modules, 'vizy/core/mark/link'],
        field: {
            ...editorManifest.field,
            linkSettings: [],
            linkAttributes: [{
                name: 'nofollow',
                label: 'No follow',
                type: 'boolean',
                default: false,
                htmlAttribute: 'rel',
                htmlValue: 'nofollow',
            }],
        },
    };
    await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Original text' }] }] }, { manifest: linkManifest });
    await page.evaluate(async () => {
        const editor = (document.querySelector('vizy-toolbar') as any).editor;
        editor.commands.selectAll();
        editor.commands.setSemanticLink({ type: 'url', value: 'https://example.com', title: 'Original title', class: 'original-class', newWindow: true, nofollow: false });
        const dialog = document.createElement('vizy-link-dialog') as any;
        document.body.append(dialog);
        await dialog.openForEditor(editor, { url: 'https://example.com', text: 'Original text', openInNewTab: true, semantic: editor.getAttributes('link'), from: 1, to: 14 });
    });
    const dialog = page.locator('vizy-link-dialog');
    await expect(dialog.locator('.link-dialog__text-input')).toHaveCount(0);
    await expect(dialog.locator('.link-dialog__new-window')).toHaveCount(0);
    const nofollow = dialog.locator('[data-link-attribute="nofollow"]');
    await expect(nofollow).toHaveCount(1);
    expect(await nofollow.evaluate((element: any) => element.checked)).toBe(false);
    await expect(dialog.locator('.link-dialog__title-input')).toHaveCount(0);
    await expect(dialog.locator('.link-dialog__classes-input')).toHaveCount(0);
    await nofollow.locator('[part="control"]').click();
    expect(await nofollow.evaluate((element: any) => element.checked)).toBe(true);
    await dialog.locator('.link-dialog__url-input input').fill('https://example.com/changed');
    await dialog.locator('.link-dialog__submit').click();
    const hidden = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-toolbar') as any).editor;
        return { text: editor.getText(), attrs: editor.getAttributes('link') };
    });
    expect(hidden.text).toBe('Original text');
    expect(hidden.attrs).toMatchObject({ value: 'https://example.com/changed', title: 'Original title', class: 'original-class', newWindow: true, nofollow: true });
    await expect(dialog.getByRole('dialog')).not.toBeVisible();
    await page.evaluate(async ({ manifest }) => {
        const nested = document.createElement('vizy-editor');
        nested.id = 'nested-links';
        nested.innerHTML = '<input data-vizy-document type="hidden" name="fields[nestedLinks]">';
        document.querySelector('.vizy-editor-surface')!.append(nested);
        (window as any).Craft.Vizy.bootstrapEditor(nested.id, {
            editorContextToken: 'nested',
            document: { type: 'doc', attrs: { schemaVersion: 2 }, content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Nested text' }] }] },
            manifest: { ...manifest, field: { ...manifest.field, linkSettings: ['text', 'title', 'classes', 'newWindow', 'site'] } },
        });
    }, { manifest: linkManifest });
    await expect(page.locator('#nested-links .ProseMirror')).toBeVisible();
    await page.evaluate(async () => {
        const editor = (document.querySelector('#nested-links vizy-toolbar') as any).editor;
        editor.commands.selectAll();
        await (document.querySelector('vizy-link-dialog') as any).openForEditor(editor, { url: 'https://example.com/nested', text: 'Nested text', openInNewTab: false, from: 1, to: 12 });
    });
    await expect(dialog.locator('.link-dialog__text-input')).toHaveCount(1);
    await expect(dialog.locator('pk-checkbox')).toHaveCount(2);
    await dialog.locator('.link-dialog__title-input input').fill('Nested title');
    await dialog.locator('.link-dialog__classes-input input').fill('button primary');
    await expect(dialog.locator('.link-dialog__site')).toHaveCount(0);
    await dialog.locator('.link-dialog__submit').click();
    const nestedAttrs = await page.evaluate(() => (document.querySelector('#nested-links vizy-toolbar') as any).editor.getAttributes('link'));
    expect(nestedAttrs).toMatchObject({ title: 'Nested title', class: 'button primary', newWindow: false });
    await expect(dialog.getByRole('dialog')).not.toBeVisible();
    await page.evaluate(async () => {
        const editor = (document.querySelector('#editor') as any).editor;
        editor.commands.selectAll();
        editor.commands.setSemanticLink({ type: 'entry', targetUid: '33333333-3333-4333-8333-333333333333', siteMode: 'fixed', siteUid: '22222222-2222-4222-8222-222222222222', title: 'Retained', newWindow: true });
        await (document.querySelector('vizy-link-dialog') as any).openForEditor(editor, {
            url: '#vizy-link:entry:33333333-3333-4333-8333-333333333333', text: 'Original text', openInNewTab: true, semantic: editor.getAttributes('link'), from: 1, to: 14,
        });
    });
    await expect(dialog.locator('.link-dialog__title-input')).toHaveCount(0);
    await expect(dialog.locator('.link-dialog__site')).toHaveCount(0);
    await dialog.locator('.link-dialog__submit').click();
    const retained = await page.evaluate(() => (document.querySelector('#editor') as any).editor.getAttributes('link'));
    expect(retained).toMatchObject({ type: 'entry', siteMode: 'fixed', siteUid: '22222222-2222-4222-8222-222222222222', title: 'Retained', newWindow: true });
});

test('normalizes www and email links, supplies empty-selection text and blocks unsafe URLs', async ({ page }) => {
    const linkManifest = {
        ...editorManifest,
        enabledMarks: [...editorManifest.enabledMarks, 'link'],
        modules: [...editorManifest.modules, 'vizy/core/mark/link'],
    };
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph' }],
    }, { manifest: linkManifest });
    await page.evaluate(async () => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setTextSelection(1);
        editor.commands.focus();
        const dialog = document.createElement('vizy-link-dialog') as any;
        document.body.append(dialog);
        await dialog.openForEditor(editor, {
            url: '', text: '', openInNewTab: false,
            from: editor.state.selection.from,
            to: editor.state.selection.to,
        });
    });

    const dialog = page.locator('vizy-link-dialog');
    const url = dialog.locator('.link-dialog__url-input input');
    const submit = dialog.locator('.link-dialog__submit');
    await url.fill('javascript:alert(1)');
    await expect(submit).toHaveAttribute('disabled', '');
    await expect(dialog.locator('.link-dialog__url-field')).toContainText('Enter a safe URL or email address.');

    await url.fill('www.example.com/path');
    await expect(submit).not.toHaveAttribute('disabled', '');
    await submit.click();
    await expect(dialog.getByRole('dialog')).not.toBeVisible();

    const state = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        return { text: editor.getText(), attrs: editor.getAttributes('link'), document: editor.getJSON() };
    });
    expect(state).toMatchObject({
        text: 'https://www.example.com/path',
        document: {
            content: [{
                content: [{
                    type: 'text',
                    text: 'https://www.example.com/path',
                    marks: [expect.objectContaining({
                        type: 'link',
                        attrs: expect.objectContaining({ type: 'url', value: 'https://www.example.com/path' }),
                    })],
                }],
            }],
        },
    });

    await page.evaluate(async () => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.clearContent();
        editor.commands.setTextSelection(1);
        await (document.querySelector('vizy-link-dialog') as any).openForEditor(editor, {
            url: '', text: '', openInNewTab: false, from: 1, to: 1,
        });
    });
    await url.fill('author@example.com');
    await expect(submit).not.toHaveAttribute('disabled', '');
    await submit.click();
    const email = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        return { text: editor.getText(), attrs: editor.getAttributes('link') };
    });
    expect(email).toMatchObject({
        text: 'author@example.com',
        attrs: { type: 'email', value: 'author@example.com' },
    });
});

test('applies Enabled Link Settings Site to semantic and fallback element links', async ({ page }) => {
    const sites = [
        { id: 1, uid: '11111111-1111-4111-8111-111111111111', name: 'Site A' },
        { id: 2, uid: '22222222-2222-4222-8222-222222222222', name: 'Site B' },
    ];
    await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Linked text' }] }] }, {
        manifest: { ...editorManifest, enabledMarks: ['link'], modules: [...editorManifest.modules, 'vizy/core/mark/link'], field: { ...editorManifest.field, linkSettings: ['site'] } },
    });
    await page.evaluate((sites) => { (window as any).Craft.sites = sites; }, sites);
    for (const fallback of [false, true]) {
        await page.evaluate(async ({ fallback, sites }) => {
            const editor = (document.querySelector('vizy-editor') as any).editor;
            editor.commands.selectAll();
            editor.commands.setSemanticLink({
                type: fallback ? 'url' : 'entry',
                targetUid: fallback ? null : '33333333-3333-4333-8333-333333333333',
                value: fallback ? 'https://example.com/b#entry:123@2' : null,
                siteMode: fallback ? 'current' : 'fixed', siteUid: fallback ? null : sites[1].uid,
                title: 'Keep hidden title', class: 'keep-class', newWindow: true,
            });
            const dialog = (document.querySelector('vizy-link-dialog') ?? document.body.appendChild(document.createElement('vizy-link-dialog'))) as any;
            await dialog.openForEditor(editor, {
                url: fallback ? 'https://example.com/b#entry:123@2' : '#vizy-link:entry:33333333-3333-4333-8333-333333333333',
                text: 'Linked text', openInNewTab: true, semantic: editor.getAttributes('link'), from: 1, to: 12,
            });
        }, { fallback, sites });
        const dialog = page.locator('vizy-link-dialog');
        const select = dialog.locator('.link-dialog__site');
        await expect.poll(() => select.evaluate((el: any) => el.value)).toBe(sites[1].uid);
        await select.click();
        await select.getByRole('option', { name: 'Link to the current site', exact: true }).click();
        await dialog.locator('.link-dialog__submit').click();
        await expect(dialog.getByRole('dialog')).not.toBeVisible();
        const attrs = await page.evaluate(() => (document.querySelector('vizy-editor') as any).editor.getAttributes('link'));
        expect(attrs).toMatchObject({ siteMode: 'current', siteUid: null, title: 'Keep hidden title', class: 'keep-class', newWindow: true });
        if (fallback) expect(attrs.value).toBe('https://example.com/b#entry:123');
        await page.evaluate(async () => {
            const editor = (document.querySelector('vizy-editor') as any).editor;
            await (document.querySelector('vizy-link-dialog') as any).openForEditor(editor, {
                url: editor.getAttributes('link').value ?? '#vizy-link:entry:33333333-3333-4333-8333-333333333333',
                text: 'Linked text', openInNewTab: true, semantic: editor.getAttributes('link'), from: 1, to: 12,
            });
        });
        await select.click();
        await select.getByRole('option', { name: 'Site A', exact: true }).click();
        await expect.poll(() => select.evaluate((el: any) => el.value)).toBe(sites[0].uid);
        await dialog.locator('.link-dialog__submit').click();
        await expect(dialog.getByRole('dialog')).not.toBeVisible();
        const fixed = await page.evaluate(() => (document.querySelector('vizy-editor') as any).editor.getAttributes('link'));
        expect(fixed).toMatchObject({ siteMode: 'fixed', siteUid: sites[0].uid });
    }
});

test('shows image actions only while their editor owns focus', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: [
            { type: 'image', attrs: { assetUid: '33333333-3333-4333-8333-333333333333' } },
            { type: 'paragraph', content: [{ type: 'text', text: 'Keep this story.' }] },
        ],
    }, {
        manifest: { ...editorManifest, enabledNodes: [...editorManifest.enabledNodes, 'image'], modules: [...editorManifest.modules, 'vizy/core/node/image'] },
    });
    await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setTextSelection(2);
        editor.commands.setNodeSelection(0);
    });
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    // A loaded image selection is not user focus and must not leave controls
    // floating over another field or Craft's native full-screen image editor.
    await expect(page.locator('vizy-image-bubble[visible]')).toHaveCount(0);
    await page.locator('.vizy-image').getByRole('img').click();
    await expect(page.getByRole('toolbar', { name: 'Image actions' })).toBeVisible();
    await page.evaluate(() => {
        const input = document.createElement('input');
        input.setAttribute('aria-label', 'Other field');
        document.body.append(input);
    });
    await page.getByRole('textbox', { name: 'Other field' }).click();
    await expect(page.locator('vizy-image-bubble[visible]')).toHaveCount(0);
    await page.locator('.vizy-image').getByRole('img').click();
    await expect(page.getByRole('toolbar', { name: 'Image actions' })).toBeVisible();
    await expect(page.locator('.ProseMirror')).toContainText('Keep this story.');
});

for (const updating of [false, true]) for (const control of ['size', 'transform']) {
    test(`applies image ${updating ? 'Update' : 'Insert'} after choosing ${control}`, async ({ page }) => {
        const attrs = { assetUid: '33333333-3333-4333-8333-333333333333', siteMode: 'current', altMode: 'custom', alt: 'Before', size: 'default', link: null };
        await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: updating ? [{ type: 'image', attrs }] : [
            { type: 'paragraph' },
            { type: 'paragraph', content: [{ type: 'text', text: 'Keep the existing story.' }] },
        ] }, {
            manifest: { ...editorManifest, enabledNodes: [...editorManifest.enabledNodes, 'image'], modules: [...editorManifest.modules, 'vizy/core/node/image'] },
        });
        await page.evaluate(async ({ updating, attrs }) => {
            const preview = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="blue"/></svg>');
            (window as any).Craft.sendActionRequest = () => Promise.resolve({ data: { url: preview } });
            const editor = (document.querySelector('vizy-editor') as any).editor;
            if (updating) editor.commands.setNodeSelection(0);
            // Insert from a cold editor, before the author places a caret. Its
            // bootstrap selection must not replace the whole existing document.
            const dialog = document.createElement('vizy-image-dialog') as any;
            document.body.append(dialog);
            await dialog.openForEditor(editor, {
                assetUid: attrs.assetUid, assetId: 12, previewUrl: preview, alt: 'Changed alt', title: '', linkUrl: '', openInNewTab: false, size: 'default', transform: '', updating,
                ...(updating ? { originalAttrs: attrs } : {}),
            }, { focus: false, transforms: [{ handle: 'thumb', name: 'Thumbnail' }] });
        }, { updating, attrs });
        const dialog = page.locator('vizy-image-dialog');
        const select = dialog.locator(`.image-dialog__${control}`);
        await select.click();
        await select.getByRole('option', { name: control === 'size' ? 'Small' : 'Thumbnail', exact: true }).click();
        await expect(select.getByRole('listbox')).not.toBeVisible();
        await dialog.getByRole('button', { name: updating ? 'Update' : 'Insert', exact: true }).click();
        await expect(dialog.getByRole('dialog')).not.toBeVisible();
        const images = await page.evaluate(() => {
            const result: any[] = [];
            (document.querySelector('vizy-editor') as any).editor.state.doc.descendants((node: any) => { if (node.type.name === 'image') result.push(node.attrs); });
            return result;
        });
        expect(images).toHaveLength(1);
        if (!updating) await expect(page.locator('.ProseMirror')).toContainText('Keep the existing story.');
        expect(images[0]).toMatchObject({ assetUid: attrs.assetUid, alt: 'Changed alt', size: control === 'size' ? 'small' : 'default' });
    });
}

for (const contentDirection of ['ltr', 'rtl'] as const) {
    test(`uses ${contentDirection} field orientation independently of the CP shell`, async ({ page }) => {
        await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [] }, { contentDirection });
        const shellDirection = contentDirection === 'rtl' ? 'ltr' : 'rtl';
        await page.evaluate((direction) => { document.documentElement.dir = direction; }, shellDirection);
        for (const css of manifest['field/src/ts/vizy.ts'].css ?? []) {
            await page.addStyleTag({ url: `${HARNESS_URL}${css}` });
        }
        await expect(page.locator('.ProseMirror')).toHaveCSS('direction', contentDirection);
        await expect(page.locator('vizy-toolbar')).toHaveCSS('direction', shellDirection);
        await page.locator('.ProseMirror').fill('العربية مرحبًا — עברית שלום — QA 123');
        await expect(page.locator('.ProseMirror')).toHaveText('العربية مرحبًا — עברית שלום — QA 123');
    });
}

test('honors Initial Rows independently for root and Hosted editors', async ({ page }) => {
    await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [] }, {
        manifest: { ...editorManifest, field: { ...editorManifest.field, initialRows: 20 } },
    });
    for (const css of manifest['field/src/ts/vizy.ts'].css ?? []) {
        await page.addStyleTag({ url: `${HARNESS_URL}${css}` });
    }
    const heights = await page.evaluate(async (baseManifest) => {
        const root = document.querySelector('vizy-editor') as any;
        const measure = (element: any) => {
            const style = getComputedStyle(element.editor.view.dom);
            return Number.parseFloat(style.minHeight) / Number.parseFloat(style.lineHeight);
        };
        const rootRows = measure(root);
        const hostedRows = [];
        const hostedHeights = [];
        for (const rows of [1, 0, undefined]) {
            const nested = document.createElement('vizy-editor') as any;
            nested.id = `rows-${rows ?? 'default'}`;
            nested.dataset.vizyHosted = '';
            nested.innerHTML = '<input data-vizy-document type="hidden">';
            root.querySelector('.vizy-editor-surface').append(nested);
            (window as any).Craft.Vizy.bootstrapEditor(nested.id, {
                document: { type: 'doc', attrs: { schemaVersion: 2 }, content: [] },
                manifest: { ...baseManifest, field: { ...baseManifest.field, initialRows: rows } },
                editorContextToken: 'hosted-rows',
                hosted: { depth: 1, entryFieldUid: 'field', parentFieldUid: 'field', blockUid: 'rows', placementUid: nested.id },
            });
            await new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));
            hostedRows.push(measure(nested));
            hostedHeights.push(nested.editor.view.dom.getBoundingClientRect().height / Number.parseFloat(getComputedStyle(nested.editor.view.dom).lineHeight));
        }
        root.editor.commands.setContent({ type: 'doc', content: Array.from({ length: 40 }, () => ({ type: 'paragraph', content: [{ type: 'text', text: 'Growing content' }] })) });
        return { rootRows, hostedRows, hostedHeights, grew: root.editor.view.dom.getBoundingClientRect().height > Number.parseFloat(getComputedStyle(root.editor.view.dom).minHeight) };
    }, editorManifest);
    expect(heights.rootRows).toBeCloseTo(20);
    expect(heights.hostedRows[0]).toBeCloseTo(1);
    expect(heights.hostedRows[1]).toBe(0);
    expect(heights.hostedRows[2]).toBeCloseTo(7);
    expect(heights.hostedHeights[0]).toBeLessThan(2);
    expect(heights.hostedHeights[1]).toBeLessThan(2);
    expect(heights.grew).toBe(true);
});

for (const pasteAsPlainText of [false, true]) {
    test(`respects Plain Text Paste ${pasteAsPlainText}`, async ({ page }) => {
        await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [] }, {
            manifest: { ...editorManifest, field: { ...editorManifest.field, pasteAsPlainText } },
        });
        for (const htmlOnly of [false, true]) {
            const result = await page.evaluate((htmlOnly) => {
                const editor = (document.querySelector('vizy-editor') as any).editor;
                editor.commands.clearContent();
                editor.commands.focus('end');
                const data = new DataTransfer();
                data.setData('text/html', '<p><strong>Clipboard</strong></p><p><em>Second</em></p>');
                if (!htmlOnly) data.setData('text/plain', 'Clipboard\nSecond');
                const event = new ClipboardEvent('paste', { bubbles: true, cancelable: true });
                // Firefox does not copy supplied clipboardData from event init.
                Object.defineProperty(event, 'clipboardData', { value: data });
                editor.view.dom.dispatchEvent(event);
                const marks: string[] = [];
                editor.state.doc.descendants((node: any) => node.marks.forEach((mark: any) => marks.push(mark.type.name)));
                const text = editor.getText();
                editor.commands.undo();
                const undone = editor.getText();
                editor.commands.redo();
                return { text, marks, undone, redone: editor.getText() };
            }, htmlOnly);
            expect(result.text).toBe('Clipboard\n\nSecond');
            expect(result.marks).toEqual(pasteAsPlainText ? [] : ['bold', 'italic']);
            expect(result.undone).toBe('');
            expect(result.redone).toBe(result.text);
        }
    });
}

for (const outcome of ['inserted', 'refused', 'failed', 'never returned'] as const) {
    test(`a save made while a pasted Block is loading waits for it (${outcome})`, async ({ page }) => {
        // Craft always has jQuery, which the submit queue needs before it installs.
        await page.addInitScript(() => {
            (window as any).$ = Object.assign(
                () => ({ data: () => undefined, trigger() {} }),
                { event: { special: {} }, Event: (type: string, properties: object) => ({ type, ...properties }) },
            );
        });
        await mount(page, {
            type: 'doc', attrs: { schemaVersion: 2 }, content: [
                leafBlock('moved', { heading: 'Kept heading' }),
                { type: 'paragraph', content: [{ type: 'text', text: 'Outro' }] },
            ],
        }, outcome === 'refused' ? { manifest: {
            ...editorManifest,
            field: { ...editorManifest.field, maxBlocks: 1 },
        } as any } : {});
        await page.evaluate((outcome) => {
            const element = document.querySelector('vizy-editor') as any;
            const state = window as any;
            const request = state.Craft.sendActionRequest;
            const held = new Promise<void>((resolve) => { state.__renderFields = resolve; });
            state.Craft.sendActionRequest = async (...args: unknown[]) => {
                await held;
                if (outcome === 'failed') throw new Error('Request failed');
                return request(...args);
            };
            state.__notices = [];
            state.Craft.cp = { displayNotice: (message: string) => state.__notices.push(message) };
            state.__saves = [];
            const form = element.closest('form') as HTMLFormElement;
            form.addEventListener('submit', (event) => {
                event.preventDefault();
                state.__saves.push(new FormData(form).get('fields[body]'));
            });
            element.editor.commands.setNodeSelection(0);
            const data = new DataTransfer();
            for (const type of [outcome === 'refused' ? 'copy' : 'cut', 'paste']) {
                if (type === 'paste') element.editor.commands.focus('end');
                const event = new Event(type, { bubbles: true, cancelable: true });
                Object.defineProperty(event, 'clipboardData', { value: data });
                element.editor.view.dom.dispatchEvent(event);
            }
            form.requestSubmit();
        }, outcome);

        const saves = () => page.evaluate(() => (window as any).__saves as string[]);
        expect(await saves()).toEqual([]);
        if (outcome === 'never returned') {
            await expect.poll(() => page.evaluate(() => (window as any).__notices))
                .toEqual(['Waiting for a pasted block to finish loading before saving.']);
            expect(await saves()).toEqual([]);
        } else {
            await page.evaluate(() => (window as any).__renderFields());
        }
        if (outcome === 'refused') {
            await expect(page.locator('[data-vizy-clipboard-status]')).toContainText('Block limits');
            expect(await saves()).toEqual([]);
            // The author has seen the notice, so saving again goes ahead.
            await page.evaluate(() => document.querySelector('form')!.requestSubmit());
        }
        await expect.poll(async () => (await saves()).length, { timeout: 15_000 }).toBe(1);
        const saved = JSON.parse((await saves())[0]);
        const blocks = saved.content.filter((node: any) => node.type === 'vizyBlock');
        expect(blocks).toHaveLength(1);
        expect(blocks[0].attrs.fieldSlots).toEqual({ heading: 'Kept heading' });
    });
}

test('Paste as Plain Text still restores private Vizy Block slices', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: [leafBlock('private-plain-text')],
    }, {
        manifest: { ...editorManifest, field: { ...editorManifest.field, pasteAsPlainText: true } },
    });
    const result = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const editor = element.editor;
        editor.commands.setNodeSelection(0);
        const data = new DataTransfer();
        const cut = new Event('cut', { bubbles: true, cancelable: true });
        Object.defineProperty(cut, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(cut);
        const afterCut = editor.getJSON();
        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(paste);
        return {
            afterCut,
            plain: data.getData('text/plain'),
            privateSlice: data.getData('application/x-vizy-opaque-slice+json'),
        };
    });
    expect(result.afterCut.content ?? []).not.toContainEqual(expect.objectContaining({ type: 'vizyBlock' }));
    expect(result.privateSlice).not.toBe('');
    expect(result.plain).toBe('Vizy content');
    await waitForPastedBlock(page, 'private-plain-text');
    const afterPaste = await page.evaluate(() => (document.querySelector('vizy-editor') as any).editor.getJSON());
    expect(afterPaste.content).toContainEqual(expect.objectContaining({
        type: 'vizyBlock',
        attrs: expect.objectContaining({ blockTypeUid: 'type' }),
    }));
    // The clipboard's plain-text label must not be pasted as well.
    expect(JSON.stringify(afterPaste)).not.toContain('Vizy content');
});

test('ordinary text beginning with unsupported uses the native clipboard path', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'unsupported formats' }] }],
    });
    const result = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setTextSelection({ from: 1, to: 20 });
        const outcomes = ['copy', 'cut'].map((action) => {
            const data = new DataTransfer();
            const event = new Event(action, { bubbles: true, cancelable: true });
            Object.defineProperty(event, 'clipboardData', { value: data });
            editor.view.dom.dispatchEvent(event);
            return {
                action,
                prevented: event.defaultPrevented,
                privateSlice: data.getData('application/x-vizy-opaque-slice+json'),
                plain: data.getData('text/plain'),
            };
        });
        return { outcomes, text: editor.getText() };
    });
    expect(result.outcomes).toEqual([
        { action: 'copy', prevented: true, privateSlice: '', plain: 'unsupported formats' },
        { action: 'cut', prevented: true, privateSlice: '', plain: 'unsupported formats' },
    ]);
    expect(result.text).toBe('');
});

test('normalizes external HTML through the destination capability schema', async ({ page }) => {
    await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [] });
    const result = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        const paste = (html: string, text: string) => {
            const data = new DataTransfer();
            data.setData('text/html', html);
            data.setData('text/plain', text);
            const event = new ClipboardEvent('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(event, 'clipboardData', { value: data });
            editor.view.dom.dispatchEvent(event);
        };

        paste(`
            <h4>Introduction</h4>
            <p class="MsoListParagraph" style="mso-list:l0 level1 lfo1"><span style="mso-list:Ignore">· </span><strong>First</strong></p>
            <p class="MsoListParagraph" style="mso-list:l0 level1 lfo1"><span style="mso-list:Ignore">· </span>Second</p>
            <table><tr><th>Name</th><th>Value</th></tr><tr><td>Alpha</td><td>One</td></tr></table>
            <img src="https://example.test/external.jpg" alt="External">
        `, 'Introduction\nFirst\nSecond\nName Value\nAlpha One');

        const blocks: Array<{ type: string; text: string; marks: string[] }> = [];
        editor.state.doc.forEach((node: any) => {
            const marks: string[] = [];
            node.descendants((child: any) => child.marks.forEach((mark: any) => marks.push(mark.type.name)));
            blocks.push({ type: node.type.name, text: node.textContent, marks });
        });

        editor.commands.clearContent();
        paste('<img src="https://example.test/only.jpg" alt="External">', 'External image');
        return { blocks, fallback: editor.getText() };
    });

    expect(result.blocks).toEqual([
        { type: 'paragraph', text: 'Introduction', marks: [] },
        { type: 'paragraph', text: 'First', marks: ['bold'] },
        { type: 'paragraph', text: 'Second', marks: [] },
        { type: 'paragraph', text: 'Name — Value', marks: [] },
        { type: 'paragraph', text: 'Alpha — One', marks: [] },
    ]);
    expect(result.fallback).toBe('External image');
});

test('owns one EditorView and direct light-DOM NodeViews', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [
            { type: 'paragraph', content: [{ type: 'text', text: 'Hello' }] },
            leafBlock('block'),
        ],
    });
    await expect(page.locator('.ProseMirror')).toHaveCount(1);
    await expect(page.locator('vizy-block[data-block-uid="block"]')).toHaveCount(1);
    await expect(page.locator('vizy-slot')).toHaveCount(0);
    await expect(page.locator('.ProseMirror p')).toContainText('Hello');
    await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        element.editor.commands.setTextSelection(6);
        element.editor.commands.insertContent(' world');
    });
    await expect(page.locator('.ProseMirror')).toContainText('Hello world');
});

test('adopts an initial FieldLayout before paint without a request or dirty state', async ({ page }) => {
    const block = leafBlock('preloaded');
    await mount(
        page,
        { type: 'doc', attrs: { schemaVersion: 2 }, content: [block] },
        {
            disableIntersectionObserver: true,
            initialFieldLayouts: [{
                requestId: '',
                documentRevision: 0,
                blockHash: 'server-trusted',
                blockUid: 'preloaded',
                blockTypeUid: 'type',
                fieldLayoutUid: 'layout',
                fieldLayoutHash: 'hash',
                hostNamespace: 'vizyHost[preloaded]',
                html: '<div class="flex-fields" data-preloaded-layout></div>',
                headHtml: '',
                bodyHtml: '',
                fields: [],
                tabLabels: [],
            }],
        },
    );

    const preloaded = page.locator('vizy-block[data-block-uid="preloaded"]');
    await expect(preloaded).toHaveAttribute('field-layout', 'mounted');
    await expect(preloaded.locator('[data-preloaded-layout]')).toHaveCount(1);
    expect(await page.evaluate(() => (window as any).__layoutBlocks)).toBe(0);
    expect(await page.evaluate(() => (document.querySelector('vizy-editor') as any).isDirty)).toBe(false);
});

for (const secondFails of [false, true]) {
    test(`isolates same-UID Block tabs and ${secondFails ? 'failure' : 'mount'} state between editors`, async ({ page }) => {
        const document = { type: 'doc', attrs: { schemaVersion: 2 }, content: [leafBlock('shared')] };
        const layout = {
            requestId: '', documentRevision: 0, blockHash: 'server-trusted',
            blockUid: 'shared', blockTypeUid: 'type', fieldLayoutUid: 'layout', fieldLayoutHash: 'hash',
            hostNamespace: 'vizyHost[first]', headHtml: '', bodyHtml: '', fields: [],
            html: '<div class="flex-fields">First pane</div><div class="flex-fields">Second pane</div>',
            tabLabels: ['Content', 'Details'],
        };
        await mount(page, document, { initialFieldLayouts: [layout] });
        // The isolated page needs Craft's pane visibility utility for this check.
        await page.addStyleTag({ content: '.flex-fields.hidden { display: none !important; }' });
        await page.evaluate(({ content, manifest, layout, secondFails }) => {
            const second = window.document.createElement('vizy-editor');
            second.id = 'second';
            second.innerHTML = '<input data-vizy-document type="hidden" name="fields[second]">';
            window.document.querySelector('form')!.append(second);
            (window as any).Craft.Vizy.bootstrapEditor('second', {
                document: content, manifest, editorContextToken: 'second',
                initialFieldLayouts: [secondFails
                    ? {
                        ok: false,
                        blockUid: 'shared',
                        error: 'renderFailed',
                        message: 'Second editor layout failed.',
                        detail: 'RuntimeException: simulated server trace',
                    }
                    : { ...layout, hostNamespace: 'vizyHost[second]', tabLabels: ['Summary', 'Settings'] }],
            });
        }, { content: document, manifest: editorManifest, layout, secondFails });
        const first = page.locator('#editor vizy-block');
        const second = page.locator('#second vizy-block');
        await expect(second).toHaveAttribute('field-layout', secondFails ? 'error' : 'mounted');
        await expect(first).toHaveAttribute('field-layout', 'mounted');
        await expect(first.getByRole('tab', { name: 'Details', exact: true })).toBeVisible();
        if (secondFails) {
            await expect(second).toContainText('Second editor layout failed.');
            expect(await second.evaluate((element: any) => element.fieldLayoutErrorDetail)).toContain('Code: renderFailed');
            await second.getByText('Technical details', { exact: true }).click();
            await expect(second).toContainText('Code: renderFailed');
            await expect(second).toContainText('Detail: RuntimeException: simulated server trace');
        } else {
            await second.getByRole('tab', { name: 'Settings', exact: true }).click();
            await expect(second.locator('.flex-fields').nth(1)).toBeVisible();
            await expect(first.locator('.flex-fields').nth(0)).toBeVisible();
            await expect(first.locator('.flex-fields').nth(1)).toBeHidden();
        }
    });
}

test('unchanged widgets preserve accepted canonical values while edits, reversions and capture retries persist', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: [leafBlock('normalized', { relation: [1], text: 'Original' })],
    }, {
        initialFieldLayouts: [{
            requestId: '', documentRevision: 0, blockHash: 'server-trusted',
            blockUid: 'normalized', blockTypeUid: 'type', fieldLayoutUid: 'layout', fieldLayoutHash: 'hash',
            hostNamespace: 'vizyHost[normalized]', headHtml: '', bodyHtml: '', tabLabels: [],
            html: '<div id="relation"><input type="hidden" name="vizyHost[normalized][relation][]" value="1"></div>'
                + '<div id="text"><input name="vizyHost[normalized][text]" value="Original"></div>'
                + '<div id="matrix"></div>',
            fields: [
                { fieldLayoutElementUid: 'relation', fieldUid: 'relation-field', fieldHandle: 'relation', fieldType: 'Entries', adapterId: 'craft.entries', wrapperId: 'relation' },
                { fieldLayoutElementUid: 'text', fieldUid: 'text-field', fieldHandle: 'text', fieldType: 'PlainText', adapterId: 'craft.plainText', wrapperId: 'text' },
                { fieldLayoutElementUid: 'matrix', fieldUid: 'matrix-field', fieldHandle: 'matrix', fieldType: 'Matrix', adapterId: 'craft.matrix', wrapperId: 'matrix', matrixAnchorUid: 'canonical-anchor' },
            ],
        }],
    });
    await expect(page.locator('vizy-block')).toHaveAttribute('field-layout', 'mounted');
    const result = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const relation = document.querySelector('#relation input') as HTMLInputElement;
        const text = document.querySelector('#text input') as HTMLInputElement;
        const flush = () => JSON.parse(element.flush('serialize'));
        const block = (document: any) => document.content.find((node: any) => node.type === 'vizyBlock').attrs;
        const edit = (input: HTMLInputElement, value: string) => {
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        };
        const initial = block(flush());
        edit(relation, '2');
        const submitted = flush();
        const submission = element.beginSubmission();
        block(submitted).fieldSlots.relation = [2];
        block(submitted).matrixAnchorUid = 'draft-anchor';
        element.acceptServerResult({
            requestKind: 'autosave', submittedClientRevision: submission.clientRevision,
            canonicalDocument: submitted, success: true, finalizationStatus: 'pending',
        }, submission.generation);
        const unchanged = Array.from({ length: 3 }, () => ({ document: flush(), dirty: element.isDirty }));
        edit(relation, '3');
        const edited = block(flush());
        edit(relation, '1');
        const reverted = block(flush());
        edit(relation, '4');
        text.remove();
        let failed = false;
        try { flush(); } catch { failed = true; }
        document.querySelector('#text')!.append(text);
        const retried = block(flush());
        edit(text, 'Changed');
        const textEdited = block(flush());
        edit(text, 'Original');
        return { initial, submitted, unchanged, edited, reverted, failed, retried, textEdited, textReverted: block(flush()) };
    });
    expect(result.initial.fieldSlots.relation).toEqual([1]);
    for (const state of result.unchanged) {
        expect(state.document).toEqual(result.submitted);
        expect(state.dirty).toBe(false);
    }
    expect(result.edited.fieldSlots.relation).toEqual(['3']);
    expect(result.reverted.fieldSlots.relation).toEqual(['1']);
    expect(result.reverted.matrixAnchorUid).toBe('draft-anchor');
    expect(result.failed).toBe(true);
    expect(result.retried.fieldSlots.relation).toEqual(['4']);
    expect(result.textEdited.fieldSlots.text).toBe('Changed');
    expect(result.textReverted.fieldSlots.text).toBe('Original');
});

test('cancels submission and omits stale JSON when a live Block field cannot be captured', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: [leafBlock('capture-failure', { text: 'Stored' })],
    }, {
        initialFieldLayouts: [{
            requestId: '', documentRevision: 0, blockHash: 'trusted',
            blockUid: 'capture-failure', blockTypeUid: 'type', fieldLayoutUid: 'layout', fieldLayoutHash: 'hash',
            hostNamespace: 'vizyHost[capture-failure]', headHtml: '', bodyHtml: '', tabLabels: [],
            html: '<div id="capture-text"><input name="vizyHost[capture-failure][text]" value="Stored"></div>',
            fields: [{
                fieldLayoutElementUid: 'text', fieldUid: 'text-field', fieldHandle: 'text',
                fieldType: 'PlainText', adapterId: 'craft.plainText', wrapperId: 'capture-text',
            }],
        }],
    });
    await expect(page.locator('vizy-block')).toHaveAttribute('field-layout', 'mounted');
    const result = await page.evaluate(() => {
        const form = document.querySelector('form')!;
        document.querySelector('#capture-text input')!.remove();
        let downstreamSubmit = false;
        form.addEventListener('submit', () => { downstreamSubmit = true; }, true);
        const submit = new SubmitEvent('submit', { bubbles: true, cancelable: true });
        form.dispatchEvent(submit);
        const formData = new FormData(form);
        const notice = document.querySelector('[data-vizy-capture-status]');
        return {
            prevented: submit.defaultPrevented,
            downstreamSubmit,
            hasStaleDocument: formData.has('fields[body]'),
            notice: notice?.textContent ?? '',
            hidden: (notice as HTMLElement | null)?.hidden ?? true,
            role: notice?.shadowRoot?.querySelector('[role]')?.getAttribute('role'),
            element: notice?.localName,
        };
    });
    expect(result).toMatchObject({
        prevented: true,
        downstreamSubmit: false,
        hasStaleDocument: false,
        hidden: false,
        role: 'alert',
        element: 'pk-alert',
    });
    expect(result.notice).toContain('was not saved');
});

test('large documents batch-mount every FieldLayout when bootstrap is empty', async ({ page }) => {
    const content = Array.from({ length: 500 }, (_, index) => leafBlock(`block-${index}`));
    await mount(
        page,
        { type: 'doc', attrs: { schemaVersion: 2 }, content },
        { layoutSuccess: true },
    );
    await expect(page.locator('vizy-block')).toHaveCount(500);
    // Full SSR is the production path; empty-bootstrap harness falls back to
    // eager batched opens (BATCH_LIMIT 25 → 20 requests for 500 Blocks).
    await expect.poll(() => page.evaluate(() => (window as any).__layoutBlocks)).toBe(500);
    expect(await page.evaluate(() => (window as any).__layoutRequests)).toBe(20);
});

test('preserves unsupported content while other editor content remains editable', async ({ page }) => {
    const original = {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [
            { type: 'paragraph', content: [{ type: 'text', text: 'Before' }] },
            { type: 'futureNode', attrs: { secret: 'RAW_SENTINEL', html: '<script>bad()</script>' } },
            { type: 'paragraph', content: [{ type: 'text', text: 'After' }] },
        ],
    };
    await mount(page, original);
    const placeholder = page.locator('.vizy-unsupported-block');
    await expect(placeholder).toHaveText('Unsupported content — preserved but not editable');
    await expect(placeholder).not.toHaveAttribute('data-raw');
    await expect(page.locator('.ProseMirror')).not.toContainText('RAW_SENTINEL');
    await expect(page.locator('[data-vizy-unsupported-status]')).toContainText(
        'Vizy has preserved it and will keep it unchanged when you save.',
    );
    expect(await page.evaluate(() => (window as any).bad)).toBeUndefined();

    const copy = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const editor = element.editor;
        let position = -1;
        editor.state.doc.descendants((node: any, pos: number) => {
            if (node.type.name === 'unsupportedNode') position = pos;
        });
        editor.commands.setNodeSelection(position);
        const data = new DataTransfer();
        let rejection: unknown = null;
        editor.view.dom.addEventListener('vizy-clipboard-rejected', (event: Event) => {
            rejection = (event as CustomEvent).detail;
        }, { once: true });
        const event = new Event('copy', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(event);
        return {
            prevented: event.defaultPrevented,
            privateSlice: data.getData('application/x-vizy-opaque-slice+json'),
            rejection,
            notice: element.querySelector('[data-vizy-clipboard-status]')?.textContent ?? '',
        };
    });
    expect(copy).toMatchObject({
        prevented: true,
        privateSlice: '',
        rejection: { code: 'opaqueClipboardUnsupported', operation: 'copy' },
    });
    expect(copy.notice).toContain('cannot be copied or cut');

    const cut = await page.locator('vizy-editor').evaluate((element: any) => {
        const editor = element.editor;
        const data = new DataTransfer();
        let rejection: unknown = null;
        editor.view.dom.addEventListener('vizy-clipboard-rejected', (event: Event) => {
            rejection = (event as CustomEvent).detail;
        }, { once: true });
        const event = new Event('cut', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(event);
        return {
            prevented: event.defaultPrevented,
            privateSlice: data.getData('application/x-vizy-opaque-slice+json'),
            rejection,
            notice: element.querySelector('[data-vizy-clipboard-status]')?.textContent ?? '',
        };
    });
    expect(cut).toMatchObject({
        prevented: true,
        privateSlice: '',
        rejection: { code: 'opaqueClipboardUnsupported', operation: 'cut' },
    });
    expect(cut.notice).toContain('cannot be copied or cut');

    const flushed = await page.locator('vizy-editor').evaluate((element: any) => JSON.parse(element.flush('submit')));
    expect(flushed).toEqual(original);

    await page.locator('.ProseMirror p').first().fill('Before, edited');
    const edited = await page.locator('vizy-editor').evaluate((element: any) => JSON.parse(element.flush('submit')));
    expect(edited.content[0].content[0].text).toBe('Before, edited');
    expect(edited.content[1]).toEqual(original.content[1]);
});

test('reopened upload failures can retry without resaving or replacing new edits', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Saved text' }] }],
    }, { finalization: { finalizationStatus: 'failed', finalizationErrors: [{ message: 'Private server path' }], retryToken: 'retry-token' } });
    const notice = page.locator('[data-vizy-upload-status]');
    await expect(notice).toContainText('Some files could not be uploaded');
    await expect(notice).not.toContainText('Private server path');
    expect(await page.locator('vizy-editor').evaluate((element: any) => element.fullySaved)).toBe(false);
    await page.locator('.ProseMirror p').fill('Unsaved next edit');
    await page.evaluate(() => {
        (window as any).__retryCalls = [];
        (window as any).Craft.sendActionRequest = async (method: string, action: string, config: any) => {
            (window as any).__retryCalls.push({ method, action, data: config.data });
            return { data: { success: true, finalizationStatus: 'complete', retryToken: null,
                canonicalDocument: { type: 'doc', attrs: { schemaVersion: 2 }, content: [] } } };
        };
    });
    await page.getByRole('button', { name: 'Retry uploads', exact: true }).click();
    await expect(notice).toContainText('Uploads completed');
    await expect(page.locator('.ProseMirror p')).toHaveText('Unsaved next edit');
    expect(await page.evaluate(() => (window as any).__retryCalls)).toEqual([
        { method: 'POST', action: 'vizy/finalization/retry', data: { retryToken: 'retry-token' } },
    ]);
    expect(await page.locator('vizy-editor').evaluate((element: any) => ({dirty: element.isDirty, status: element.finalizationState.status})))
        .toEqual({ dirty: true, status: 'complete' });
    // Craft can detach and later remount the same field element.
    await page.locator('vizy-editor').evaluate(async (element: any) => {
        const parent = element.parentElement;
        element.remove();
        await new Promise((resolve) => setTimeout(resolve, 10));
        parent.append(element);
    });
    await expect.poll(() => page.locator('vizy-editor').evaluate((element: any) => element.editor !== null)).toBe(true);
    expect(await page.locator('vizy-editor').evaluate((element: any) => element.finalizationState.status)).toBe('complete');
});

test('upload retries recover from request failures and ignore results superseded by a save', async ({ page }) => {
    await mount(page, { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Saved' }] }] }, {
        finalization: { finalizationStatus: 'failed', retryToken: 'original-token' },
    });
    await page.evaluate(() => {
        (window as any).Craft.sendActionRequest = async () => { throw new Error('Network unavailable'); };
    });
    const retry = page.getByRole('button', { name: 'Retry uploads', exact: true });
    await retry.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-vizy-upload-status]').getByRole('status')).toBeVisible();
    await expect(retry).toBeEnabled();
    await expect(page.locator('[data-vizy-upload-status]')).toContainText('Some files could not be uploaded');

    await page.evaluate(() => {
        (window as any).Craft.sendActionRequest = () => new Promise((resolve) => { (window as any).__finishRetry = resolve; });
    });
    await retry.click();
    await expect(retry).toBeDisabled();
    await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const metadata = element.beginSubmission();
        element.acceptServerResult({ requestKind: 'save', submittedClientRevision: metadata.clientRevision,
            canonicalDocument: element.editor.getJSON(), success: true,
            finalizationStatus: 'failed', retryToken: 'new-token' }, metadata.generation);
        (window as any).__finishRetry({ data: { success: true, finalizationStatus: 'complete', retryToken: null } });
    });
    await expect(retry).toBeEnabled();
    expect(await page.locator('vizy-editor').evaluate((element: any) => element.finalizationState))
        .toMatchObject({ status: 'failed', retryToken: 'new-token' });
});

test('draft uploads explain publication deferral without offering a retry', async ({ page }) => {
    await mount(page, { type: 'doc', content: [] }, {
        finalization: { finalizationStatus: 'pending', finalizationDeferredReason: 'draftDeferredUntilCanonicalPublish', retryToken: null },
    });
    await expect(page.locator('[data-vizy-upload-status]')).toContainText('Files will finish uploading when you publish this draft');
    await expect(page.getByRole('button', { name: 'Retry uploads' })).toHaveCount(0);
});

test('tracks persisted content separately from finalization and ignores stale generations', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Before' }] }],
    });
    const state = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        element.editor.commands.setContent({
            type: 'doc',
            attrs: { schemaVersion: 2 },
            content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Canonical' }] }],
        });
        const first = element.beginSubmission();
        const stale = element.beginSubmission();
        element.acceptServerResult({
            requestKind: 'autosave',
            submittedClientRevision: first.clientRevision,
            canonicalDocument: { type: 'doc', attrs: { schemaVersion: 2 }, content: [] },
            success: true,
            finalizationStatus: 'complete',
        }, first.generation);
        element.acceptServerResult({
            requestKind: 'autosave',
            submittedClientRevision: stale.clientRevision,
            canonicalDocument: element.editor.getJSON(),
            success: true,
            finalizationStatus: 'pending',
            finalizationErrors: [{ code: 'assetFinalization', message: 'retry' }],
            retryToken: 'signed',
        }, stale.generation);
        const pending = {
            dirty: element.isDirty,
            fullySaved: element.fullySaved,
            finalization: element.finalizationState,
            text: element.editor.getText(),
        };
        element.acceptServerResult({
            requestKind: 'autosave',
            submittedClientRevision: stale.clientRevision,
            canonicalDocument: element.editor.getJSON(),
            success: true,
            finalizationStatus: 'complete',
            retryToken: null,
        }, stale.generation);
        return { pending, complete: element.fullySaved };
    });
    expect(state.pending).toMatchObject({
        dirty: false,
        fullySaved: false,
        finalization: { status: 'pending', retryToken: 'signed' },
        text: 'Canonical',
    });
    expect(state.complete).toBe(true);
});

test('autosave normalization preserves text selection and undo history', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: [
            { type: 'paragraph', content: [{ type: 'text', text: 'Before' }] },
            leafBlock('history-block', { relation: ['1'] }),
        ],
    });
    const outcome = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const editor = element.editor;
        editor.commands.insertContentAt(7, ' edited');
        editor.commands.setTextSelection(10);
        const canonical = JSON.parse(element.flush('serialize'));
        const submission = element.beginSubmission();
        canonical.content.find((node: any) => node.type === 'vizyBlock').attrs.fieldSlots.relation = [1];
        element.acceptServerResult({
            requestKind: 'autosave', submittedClientRevision: submission.clientRevision,
            canonicalDocument: canonical, success: true, finalizationStatus: 'complete',
        }, submission.generation);
        const selection = editor.state.selection.from;
        const undone = editor.commands.undo();
        const afterUndo = editor.getText();
        const redone = editor.commands.redo();
        return { selection, undone, afterUndo, redone, afterRedo: editor.getText() };
    });
    expect.soft(outcome.selection).toBe(10);
    expect.soft(outcome.undone).toBe(true);
    expect.soft(outcome.afterUndo.trim()).toBe('Before');
    expect.soft(outcome.redone).toBe(true);
    expect(outcome.afterRedo.trim()).toBe('Before edited');
});

test('private cross-editor paste regenerates nested authored identities', async ({ page }) => {
    // Nested Block lives in Hosted fieldSlots (object doc), not TipTap children.
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [leafBlock('source', {
            'placement-nested': {
                type: 'doc',
                attrs: { schemaVersion: 2 },
                content: [leafBlock('nested')],
            },
        })],
    });
    const result = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setNodeSelection(0);
        editor.view.focus();
        const data = new DataTransfer();
        (window as any).__pasteRejection = null;
        editor.view.dom.addEventListener('vizy-clipboard-rejected', (event: Event) => {
            (window as any).__pasteRejection = (event as CustomEvent).detail;
        }, { once: true });
        const copy = new Event('copy', { bubbles: true, cancelable: true });
        Object.defineProperty(copy, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(copy);
        editor.commands.setContent({ type: 'doc', attrs: { schemaVersion: 2 }, content: [] });
        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(paste);
        return {
            privateData: data.getData('application/x-vizy-opaque-slice+json'),
            copyPrevented: copy.defaultPrevented,
            pastePrevented: paste.defaultPrevented,
        };
    });
    expect(result).toMatchObject({
        copyPrevented: true,
        pastePrevented: true,
    });
    expect(result.privateData).not.toBe('');
    await waitForPastedBlock(page, 'source');
    const pasted = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        // Walk TipTap + Hosted fieldSlots — regenerateAuthoredUids covers both.
        const uids: string[] = [];
        const walk = (value: unknown) => {
            if (Array.isArray(value)) {
                value.forEach(walk);
                return;
            }
            if (!value || typeof value !== 'object') return;
            const record = value as Record<string, unknown>;
            if (typeof record.blockUid === 'string') uids.push(record.blockUid);
            Object.values(record).forEach(walk);
        };
        walk(editor.getJSON());
        return { uids, rejection: (window as any).__pasteRejection };
    });
    expect(pasted.rejection).toBeNull();
    expect(pasted.uids).toHaveLength(2);
    expect(pasted.uids).not.toContain('source');
    expect(pasted.uids).not.toContain('nested');
    expect(new Set(pasted.uids).size).toBe(2);
});

for (const action of ['copy', 'cut', 'deleteUndo', 'moveUndo'] as const) {
    test(`${action} preserves live Block field edits`, async ({ page }) => {
        await mount(page, {
            type: 'doc', attrs: { schemaVersion: 2 }, content: [leafBlock('copy-live', { text: 'Stored' }), leafBlock('other')],
        }, {
            initialFieldLayouts: [{
                requestId: '', documentRevision: 0, blockHash: 'trusted', blockUid: 'copy-live',
                blockTypeUid: 'type', fieldLayoutUid: 'layout', fieldLayoutHash: 'hash',
                hostNamespace: 'vizyHost[copy-live]', headHtml: '', bodyHtml: '', tabLabels: [],
                html: '<div id="copy-text"><input name="vizyHost[copy-live][text]" value="Stored"></div>',
                fields: [{ fieldLayoutElementUid: 'text', fieldUid: 'text-field', fieldHandle: 'text', fieldType: 'PlainText', adapterId: 'craft.plainText', wrapperId: 'copy-text' }],
            }],
        });
        await expect(page.locator('vizy-block[data-block-uid="copy-live"]')).toHaveAttribute('field-layout', 'mounted');
        await page.locator('#copy-text input').fill('Unsaved edit');
        const outcome = await page.evaluate((action) => {
            const element = document.querySelector('vizy-editor') as any;
            const editor = element.editor;
            const dirtyBefore = element.isDirty;
            editor.commands.setNodeSelection(0);
            let copied = null;
            let removed = false;
            if (action === 'copy' || action === 'cut') {
                const data = new DataTransfer();
                const event = new Event(action, { bubbles: true, cancelable: true });
                Object.defineProperty(event, 'clipboardData', { value: data });
                editor.view.dom.dispatchEvent(event);
                const encoded = data.getData('application/x-vizy-opaque-slice+json');
                copied = encoded ? JSON.parse(encoded) : null;
                if (action === 'cut') {
                    removed = !editor.getJSON().content.some((node: any) => node.attrs?.blockUid === 'copy-live');
                    editor.commands.undo();
                }
            } else {
                document.querySelector('vizy-block[data-block-uid="copy-live"]')!.dispatchEvent(new CustomEvent('vizy-block-action', {
                    bubbles: true, detail: { action: action === 'deleteUndo' ? 'delete' : 'moveDown' },
                }));
                if (action === 'moveUndo') {
                    const input = document.querySelector('#copy-text input') as HTMLInputElement;
                    input.value = 'Edited after moving';
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    element.flush('serialize');
                } else {
                    removed = !editor.getJSON().content.some((node: any) => node.attrs?.blockUid === 'copy-live');
                }
                editor.commands.undo();
            }
            const content = JSON.parse(element.flush('serialize')).content;
            return { dirtyBefore, copied, removed, content };
        }, action);
        expect.soft(outcome.dirtyBefore).toBe(true);
        if (action === 'copy' || action === 'cut') expect.soft(outcome.copied?.content[0].attrs.fieldSlots.text).toBe('Unsaved edit');
        if (action === 'cut' || action === 'deleteUndo') expect.soft(outcome.removed).toBe(true);
        const restored = outcome.content.find((node: any) => node.attrs?.blockUid === 'copy-live');
        expect(restored.attrs.fieldSlots.text).toBe(action === 'moveUndo' ? 'Edited after moving' : 'Unsaved edit');
        if (action === 'moveUndo') expect(outcome.content[0].attrs.blockUid).toBe('copy-live');
        // Deferred disposal must not detach the restored Block's live widgets.
        await expect(page.locator('#copy-text input')).toHaveValue(action === 'moveUndo' ? 'Edited after moving' : 'Unsaved edit');
    });
}

test('stored content at the supported five-level Hosted depth opens, saves and pastes', async ({ page }) => {
    let document: any = { type: 'doc', attrs: { schemaVersion: 2 }, content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Deep content' }] }] };
    for (let depth = 5; depth > 0; depth--) {
        document = { type: 'doc', attrs: { schemaVersion: 2 }, content: [leafBlock(`depth-${depth}`, { 'placement-nested': document })] };
    }
    await mount(page, document);
    const saved = await page.evaluate(() => JSON.parse((window.document.querySelector('vizy-editor') as any).flush('serialize')));
    let deepest = saved;
    for (let depth = 1; depth <= 5; depth++) {
        const block = deepest.content.find((node: any) => node.type === 'vizyBlock');
        expect(block.attrs.blockUid).toBe(`depth-${depth}`);
        deepest = block.attrs.fieldSlots['placement-nested'];
    }
    expect(deepest.content[0].content[0].text).toBe('Deep content');
    await page.evaluate(() => {
        const editor = (window.document.querySelector('vizy-editor') as any).editor;
        editor.commands.setNodeSelection(0);
        const data = new DataTransfer();
        for (const action of ['copy', 'paste']) {
            const event = new Event(action, { bubbles: true, cancelable: true });
            Object.defineProperty(event, 'clipboardData', { value: data });
            editor.view.dom.dispatchEvent(event);
        }
    });
    await waitForPastedBlock(page, 'depth-1');
    deepest = await page.evaluate(() => JSON.parse((window.document.querySelector('vizy-editor') as any).flush('serialize')));
    for (let depth = 1; depth <= 5; depth++) {
        const block = deepest.content.find((node: any) => node.type === 'vizyBlock');
        expect(block.attrs.blockUid).not.toBe(`depth-${depth}`);
        deepest = block.attrs.fieldSlots['placement-nested'];
    }
    expect(deepest.content[0].content[0].text).toBe('Deep content');
});

for (const reason of ['oversized', 'readonly'] as const) {
    test(`${reason} private cut retains the source content`, async ({ page }) => {
        await mount(page, { type: 'doc', attrs: { schemaVersion: 2 }, content: [
            leafBlock('cut-guard', { text: reason === 'oversized' ? 'x'.repeat(300_000) : 'Keep me' }),
        ] });
        const outcome = await page.evaluate((reason) => {
            const element = document.querySelector('vizy-editor') as any;
            const editor = element.editor;
            if (reason === 'readonly') editor.setEditable(false);
            editor.commands.setNodeSelection(0);
            let rejected: string | null = null;
            editor.view.dom.addEventListener('vizy-clipboard-rejected', (event: Event) => {
                rejected = (event as CustomEvent).detail.code;
            }, { once: true });
            const clipboard = new DataTransfer();
            const event = new Event('cut', { bubbles: true, cancelable: true });
            Object.defineProperty(event, 'clipboardData', { value: clipboard });
            editor.view.dom.dispatchEvent(event);
            const notice = element.querySelector('[data-vizy-clipboard-status]');
            return {
                rejected,
                retained: editor.getJSON().content[0].attrs.blockUid,
                notice: notice?.textContent ?? '',
                noticeRole: notice?.shadowRoot?.querySelector('[role]')?.getAttribute('role'),
                noticeElement: notice?.localName,
            };
        }, reason);
        expect(outcome.retained).toBe('cut-guard');
        expect(outcome.rejected).toBe(reason === 'oversized' ? 'documentBytesExceeded' : null);
        if (reason === 'oversized') {
            expect(outcome.notice).toContain('too large');
            expect(outcome.noticeRole).toBe('alert');
            expect(outcome.noticeElement).toBe('pk-alert');
        }
    });
}

test('selection, keyboard Escape, and opaque malformed rejection stay harness-safe', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [
            { type: 'paragraph', content: [{ type: 'text', text: 'Select me' }] },
            leafBlock('block'),
        ],
    });
    await page.locator('.ProseMirror p').click();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.press('Escape');
    const outcome = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        const data = new DataTransfer();
        data.setData('application/x-vizy-opaque-slice+json', JSON.stringify({
            content: [{ type: 'paragraph', content: [{ type: 'text', text: 'x', marks: [{ type: '', attrs: [] }] }] }],
            openStart: 0,
            openEnd: 0,
        }));
        let rejection: unknown = null;
        editor.view.dom.addEventListener('vizy-clipboard-rejected', (event: Event) => {
            rejection = (event as CustomEvent).detail;
        }, { once: true });
        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(paste);
        return {
            text: editor.getText(),
            emptySelection: editor.state.selection.empty,
            rejection,
            notice: document.querySelector('[data-vizy-clipboard-status]')?.textContent ?? '',
        };
    });
    expect(outcome.text).toContain('Select me');
    expect(outcome.rejection).toMatchObject({ code: expect.any(String) });
    expect(outcome.notice).toContain('could not paste');
});

test('TextStyle toolbar menus apply each official value through the compiled editor', async ({ page }) => {
    const textStyleManifest = {
        ...editorManifest,
        enabledMarks: [...editorManifest.enabledMarks, 'textStyle'],
        modules: [...editorManifest.modules, 'vizy/core/mark/textStyle'],
        toolbar: {
            controls: [
                { id: 'fontFamily', kind: 'mark', label: 'Font family', icon: null, action: { command: 'textStyleControl', control: 'fontFamily' } },
                { id: 'fontSize', kind: 'mark', label: 'Font size', icon: null, action: { command: 'textStyleControl', control: 'fontSize' } },
                { id: 'textColor', kind: 'mark', label: 'Text colour', icon: null, action: { command: 'textStyleControl', control: 'textColor' } },
                { id: 'lineHeight', kind: 'mark', label: 'Line height', icon: null, action: { command: 'textStyleControl', control: 'lineHeight' } },
            ],
        },
    };
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Style every attribute' }] }],
    }, { manifest: textStyleManifest });

    await page.locator('.ProseMirror p').click();
    await page.keyboard.press('ControlOrMeta+A');

    const toolbar = page.locator('vizy-toolbar');
    for (const label of ['Font family', 'Font size', 'Text colour', 'Line height']) {
        await expect(toolbar.getByRole('button', { name: label, exact: true })).toBeVisible();
    }

    await toolbar.getByRole('button', { name: 'Font family', exact: true }).click();
    await page.locator('pk-dropdown-item[value="Georgia, serif"]').click();
    await toolbar.getByRole('button', { name: 'Font size', exact: true }).click();
    await page.locator('pk-dropdown-item[value="18px"]').click();
    await toolbar.getByRole('button', { name: 'Text colour', exact: true }).click();
    const blueText = page.locator('pk-dropdown-item[radio-group="color"][value="#2563eb"]');
    const blueHighlight = page.locator('pk-dropdown-item[radio-group="backgroundColor"][value="#dbeafe"]');
    await blueText.click();
    await expect(blueHighlight).not.toBeVisible();
    await toolbar.getByRole('button', { name: 'Text colour', exact: true }).click();
    await expect(blueHighlight).toBeVisible();
    await blueHighlight.click();
    await toolbar.getByRole('button', { name: 'Line height', exact: true }).click();
    await page.locator('pk-dropdown-item[value="1.5"]').click();

    const attrs = await page.evaluate(() => (
        document.querySelector('vizy-editor') as any
    ).editor.getAttributes('textStyle'));
    expect(attrs).toMatchObject({
        fontFamily: 'Georgia, serif',
        fontSize: '18px',
        color: '#2563eb',
        backgroundColor: '#dbeafe',
        lineHeight: '1.5',
    });
});

test('Emoji opens a searchable toolbar dropdown and inserts without a modal', async ({ page }) => {
    const emojiManifest = {
        ...editorManifest,
        enabledNodes: [...editorManifest.enabledNodes, 'emoji'],
        modules: [...editorManifest.modules, 'vizy/core/node/emoji'],
        toolbar: {
            controls: [{
                id: 'emoji',
                kind: 'node',
                label: 'Emoji',
                icon: null,
                action: { command: 'insertEmoji' },
            }],
        },
    };
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Launch ' }] }],
    }, { manifest: emojiManifest });

    await page.locator('.ProseMirror p').click();
    await page.keyboard.press('End');
    await page.locator('vizy-toolbar').getByRole('button', { name: 'Emoji', exact: true }).click();

    await expect(page.locator('vizy-emoji-dialog')).toHaveCount(0);
    const popover = page.locator('pk-popover.emoji-picker-popover');
    const picker = page.getByRole('dialog', { name: 'Emoji', exact: true });
    await expect(picker).toHaveCount(1);
    await expect(picker).toBeVisible();
    // Popover content is slotted light DOM; it is not a descendant of its shadow panel.
    const searchField = popover.locator('pk-input');
    const search = popover.getByRole('textbox', { name: 'Search emoji', exact: true });
    await expect(searchField.locator('[part="header"]')).toHaveCSS('position', 'absolute');
    await expect(searchField.locator('[part="header"]')).toHaveCSS('width', '1px');
    await expect(search).toHaveAttribute('type', 'text');
    await expect(search).toBeFocused();
    await search.fill('rocket');
    await expect(searchField.locator('[part="clear-button"]')).toHaveCount(1);
    await popover.getByRole('option', { name: 'rocket', exact: true }).click();

    const emoji = await page.evaluate(() => (
        document.querySelector('vizy-editor') as any
    ).editor.getJSON().content?.[0]?.content?.at(-1));
    expect(emoji).toMatchObject({ type: 'emoji', attrs: { name: 'rocket', emoji: '🚀' } });
    await expect(picker).not.toBeVisible();
});

test('Character Count preserves existing content above its authoring limit', async ({ page }) => {
    const characterCountManifest = {
        ...editorManifest,
        enabledExtensions: ['characterCount'],
        modules: [...editorManifest.modules, 'vizy/core/extension/characterCount'],
        extensionOptions: { characterCount: { limit: 5 } },
    };
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Existing content' }] }],
    }, { manifest: characterCountManifest });

    await expect(page.locator('.ProseMirror')).toHaveText('Existing content');
    await expect(page.locator('.vizy-character-count')).toHaveClass(/is-over-limit/);

    const outcome = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const editor = element.editor;
        const cleanAfterHydration = element.isDirty === false;
        const characters = editor.storage.characterCount.characters();
        const words = editor.storage.characterCount.words();
        editor.view.dispatch(editor.state.tr.insertText('!', 1));
        return { characters, cleanAfterHydration, textAfterIncrease: editor.getText(), words };
    });
    expect(outcome).toEqual({
        characters: 16,
        cleanAfterHydration: true,
        textAfterIncrease: 'Existing content',
        words: 2,
    });
});

test('Block limits remove dead actions and explain a policy-rejected private paste', async ({ page }) => {
    const limitedManifest = {
        ...editorManifest,
        enabledNodes: [...editorManifest.enabledNodes, 'layout', 'column'],
        internalNodes: [...editorManifest.internalNodes, 'layout', 'column'],
        modules: [...editorManifest.modules, 'vizy/core/node/layout', 'vizy/core/node/column'],
        field: { ...editorManifest.field, minBlocks: 1, maxBlocks: 1 },
        toolbar: {
            controls: [{
                id: 'addBlock',
                kind: 'action',
                label: 'Add Block',
                icon: null,
                action: { command: 'openAddBlock' },
            }],
        },
    };
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [
            { type: 'paragraph', content: [{ type: 'text', text: 'Paste here' }] },
            leafBlock('only'),
            {
                type: 'layout',
                attrs: { layoutUid: 'limited-layout', stack: 'small' },
                content: [{
                    type: 'column',
                    attrs: { columnUid: 'limited-column', span: 12 },
                    content: [leafBlock('nested-available')],
                }],
            },
        ],
    }, { manifest: limitedManifest });

    const block = page.locator('vizy-block[data-block-uid="only"]');
    await block.locator('[part="menu-trigger"]').click();
    await expect(block.locator('pk-dropdown-item[value="duplicate"]')).toHaveCount(0);
    await expect(block.locator('pk-dropdown-item[value="delete"]')).toHaveCount(0);
    await expect(page.locator('vizy-toolbar').locator('[data-vizy-toolbar-add-block]')).toHaveCount(0);

    // Add Block follows the editor selection only while the editor has focus. An
    // open menu returns focus to its trigger as it closes, which can land after
    // the selection below and hide the button again.
    await page.keyboard.press('Escape');
    await expect(block.locator('[part="menu-trigger"]')).toBeEnabled();
    await expect.poll(() => block.locator('pk-dropdown-menu').evaluate((menu: any) => menu.open)).toBe(false);

    await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        let nestedPos: number | null = null;
        editor.state.doc.descendants((node: any, pos: number) => {
            if (node.attrs?.blockUid === 'nested-available') nestedPos = pos;
        });
        editor.commands.setNodeSelection(nestedPos);
        editor.view.focus();
    });
    const addBlock = page.locator('vizy-toolbar').locator('[data-vizy-toolbar-add-block]');
    await expect(addBlock).toHaveCount(1);
    await addBlock.evaluate((button: HTMLButtonElement) => button.click());
    await expect.poll(() => page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        let rootBlocks = 0;
        let nestedBlocks = 0;
        editor.state.doc.descendants((node: any, _pos: number, parent: any) => {
            if (node.type.name !== 'vizyBlock') return;
            if (parent === editor.state.doc) rootBlocks += 1;
            if (parent?.type.name === 'column') nestedBlocks += 1;
        });
        return { rootBlocks, nestedBlocks };
    })).toEqual({ rootBlocks: 1, nestedBlocks: 2 });

    await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setTextSelection(1);
        const data = new DataTransfer();
        data.setData('application/x-vizy-opaque-slice+json', JSON.stringify({
            content: [{
                type: 'vizyBlock',
                attrs: {
                    blockUid: 'clipboard',
                    blockTypeUid: 'type',
                    enabled: true,
                    fieldSlots: {},
                },
            }],
            openStart: 0,
            openEnd: 0,
        }));
        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(paste);
    });
    // The insert, and so its refusal, waits for the pasted Block's fields to render.
    await expect(page.locator('[data-vizy-clipboard-status]')).toContainText('Block limits');
    expect(await page.evaluate(() => (document.querySelector('vizy-editor') as any).editor.getJSON().content
        .filter((node: any) => node.type === 'vizyBlock').length)).toBe(1);
});

test('Block menu Move down changes sibling order and Move up restores it', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [leafBlock('a'), leafBlock('b')],
    });
    const block = page.locator('vizy-block[data-block-uid="a"]');
    const order = () => page.locator('.ProseMirror > vizy-block').evaluateAll((blocks) =>
        blocks.map((node) => node.getAttribute('data-block-uid')));
    await block.locator('[part="menu-trigger"]').click();
    await block.locator('pk-dropdown-item[value="moveDown"]').click();
    await expect.poll(order).toEqual(['b', 'a']);
    await block.locator('[part="menu-trigger"]').click();
    await block.locator('pk-dropdown-item[value="moveUp"]').click();
    await expect.poll(order).toEqual(['a', 'b']);
});

test('collapse reopen and reorder preserve the same field-host DOM until removal disposes once', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [leafBlock('a'), leafBlock('b')],
    });
    const result = await page.evaluate(async () => {
        const element = document.querySelector('vizy-editor') as any;
        const hostA = document.querySelector('vizy-block[data-block-uid="a"] [data-vizy-field-host]') as HTMLElement | null;
        if (!hostA) return { before: false, afterReorder: false, disposed: 0, stillConnected: false, reason: 'missing-host' };
        const marker = document.createElement('input');
        marker.value = 'mounted-widget';
        hostA.append(marker);
        const block = document.querySelector('vizy-block[data-block-uid="a"]') as HTMLElement;
        const collapse = block.shadowRoot?.querySelector('[part="collapse"]') as HTMLButtonElement | null;
        collapse?.click();
        collapse?.click();
        const before = hostA.isConnected && hostA.querySelector('input')?.value === 'mounted-widget';
        element.editor.commands.setContent({
            type: 'doc',
            attrs: { schemaVersion: 2 },
            content: [
                {
                    type: 'vizyBlock',
                    attrs: { blockUid: 'b', blockTypeUid: 'type', enabled: true, fieldSlots: {} },
                    content: [],
                },
                {
                    type: 'vizyBlock',
                    attrs: { blockUid: 'a', blockTypeUid: 'type', enabled: true, fieldSlots: {} },
                    content: [],
                },
            ],
        });
        await new Promise((resolve) => queueMicrotask(resolve));
        const afterReorder = hostA.isConnected && hostA.querySelector('input')?.value === 'mounted-widget';
        let disposed = 0;
        const observer = new MutationObserver(() => {
            if (!hostA.isConnected) disposed += 1;
        });
        observer.observe(document.body, { childList: true, subtree: true });
        element.editor.commands.setContent({ type: 'doc', attrs: { schemaVersion: 2 }, content: [] });
        await new Promise((resolve) => queueMicrotask(resolve));
        observer.disconnect();
        return { before, afterReorder, disposed, stillConnected: hostA.isConnected };
    });
    expect(result.before).toBe(true);
    expect(result.afterReorder).toBe(true);
    expect(result.stillConnected).toBe(false);
    expect(result.disposed).toBeGreaterThanOrEqual(1);
});

test('composition and request-kind metadata stay isolated across out-of-order generations', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Compose' }] }],
    });
    const state = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        const editor = element.editor;
        // This tests submission metadata; avoid browser-specific mouse/End selection.
        editor.commands.setTextSelection(editor.state.doc.content.size - 1);
        editor.view.dispatch(editor.state.tr.setMeta('composition', true));
        editor.commands.insertContent('d');
        const first = element.beginSubmission();
        const second = element.beginSubmission();
        element.acceptServerResult({
            requestKind: 'livePreview',
            submittedClientRevision: second.clientRevision,
            canonicalDocument: { type: 'doc', attrs: { schemaVersion: 2 }, content: [] },
            success: true,
            finalizationStatus: 'complete',
        }, second.generation);
        const afterPreview = element.editor.getText();
        element.acceptServerResult({
            requestKind: 'autosave',
            submittedClientRevision: second.clientRevision,
            canonicalDocument: element.editor.getJSON(),
            success: true,
            finalizationStatus: 'complete',
        }, second.generation);
        return {
            afterPreview,
            fullySaved: element.fullySaved,
            ignoredFirst: first.generation !== second.generation,
        };
    });
    expect(state.afterPreview).toBe('Composed');
    expect(state.fullySaved).toBe(true);
    expect(state.ignoredFirst).toBe(true);
});

test('documents without bootstrap layouts eagerly request every FieldLayout in batched opens', async ({ page }) => {
    const content = Array.from({ length: 100 }, (_, index) => leafBlock(`lazy-${index}`));
    await mount(
        page,
        { type: 'doc', attrs: { schemaVersion: 2 }, content },
        { disableIntersectionObserver: true, layoutSuccess: true },
    );
    await expect(page.locator('vizy-block')).toHaveCount(100);
    await expect.poll(() => page.evaluate(() => (window as any).__layoutBlocks)).toBe(100);
    // Coalesced into one (or very few) batch requests — not one HTTP call per Block.
    expect(await page.evaluate(() => (window as any).__layoutRequests)).toBeLessThan(5);
    expect(await page.evaluate(() => (document.querySelector('vizy-editor') as any).isDirty)).toBe(false);
});

test('bootstrapped FieldLayouts skip client render-batch on open', async ({ page }) => {
    const content = Array.from({ length: 5 }, (_, index) => leafBlock(`ssr-${index}`));
    await mount(
        page,
        { type: 'doc', attrs: { schemaVersion: 2 }, content },
        {
            disableIntersectionObserver: true,
            layoutSuccess: true,
            initialFieldLayouts: content.map((block) => ({
                requestId: `req-${block.attrs.blockUid}`,
                documentRevision: 0,
                blockHash: 'hash',
                blockUid: block.attrs.blockUid,
                blockTypeUid: 'type',
                fieldLayoutUid: 'layout',
                fieldLayoutHash: 'hash',
                hostNamespace: `vizyHost[${block.attrs.blockUid}]`,
                html: '<div></div>',
                headHtml: '',
                bodyHtml: '',
                fields: [],
                tabLabels: [],
            })),
        },
    );
    await expect(page.locator('vizy-block')).toHaveCount(5);
    // Adopted from bootstrap — safety policy should not refetch.
    expect(await page.evaluate(() => (window as any).__layoutBlocks)).toBe(0);
});

test('ten inline hosted editors boot without FieldLayout requests', async ({ page }) => {
    const minimalDocument = {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [] }],
    };
    await mount(page, minimalDocument, {
        disableIntersectionObserver: true,
        layoutSuccess: true,
    });

    await page.evaluate(({ document, manifest }) => {
        const form = window.document.querySelector('form');
        if (!form) throw new Error('formMissing');
        (window as any).__hostedBootStarted = performance.now();

        for (let index = 0; index < 10; index++) {
            const editor = window.document.createElement('vizy-editor');
            editor.id = `hosted-${index}`;
            editor.dataset.vizyHosted = '';
            editor.dataset.vizyHostedDepth = '1';

            const input = window.document.createElement('input');
            input.type = 'hidden';
            input.dataset.vizyDocument = '';
            input.value = JSON.stringify(document);

            const bootstrap = window.document.createElement('template');
            bootstrap.dataset.vizyBootstrap = '';
            bootstrap.content.textContent = JSON.stringify({
                document,
                manifest,
                editorContextToken: 'hosted-test',
                hosted: {
                    depth: 1,
                    entryFieldUid: 'field',
                    parentFieldUid: 'field',
                    blockUid: `parent-${index}`,
                    placementUid: `placement-${index}`,
                    nestedFieldUid: 'field',
                },
                initialFieldLayouts: [],
            });
            editor.append(input, bootstrap);
            form.append(editor);
        }
    }, { document: minimalDocument, manifest: editorManifest });

    await expect(page.locator('.ProseMirror')).toHaveCount(11);
    const profile = await page.evaluate(() => ({
        hostedEditors: document.querySelectorAll('vizy-editor[data-vizy-hosted]').length,
        layoutRequests: (window as any).__layoutRequests,
        bootMs: performance.now() - (window as any).__hostedBootStarted,
    }));
    expect(profile.hostedEditors).toBe(10);
    expect(profile.layoutRequests).toBe(0);
    // Timing is reported for calibration only; cross-browser CI gets no ms gate.
    console.info('Hosted Vizy browser profile', profile);
});

test('hosted nested edit flushes into data-vizy-document and notifies parent via input', async ({ page }) => {
    const minimalDocument = {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Inner' }] }],
    };
    await mount(page, minimalDocument, {
        disableIntersectionObserver: true,
        layoutSuccess: true,
    });

    await page.evaluate(({ document: nestedDoc, manifest }) => {
        const form = window.document.querySelector('form');
        if (!form) throw new Error('formMissing');

        const host = window.document.createElement('div');
        host.className = 'field';
        host.dataset.adapter = 'vizy.hosted';

        const editor = window.document.createElement('vizy-editor');
        editor.id = 'hosted-fold';
        editor.dataset.vizyHosted = '';
        editor.dataset.vizyHostedDepth = '1';

        const input = window.document.createElement('input');
        input.type = 'hidden';
        input.dataset.vizyDocument = '';
        input.value = JSON.stringify(nestedDoc);

        const bootstrap = window.document.createElement('template');
        bootstrap.dataset.vizyBootstrap = '';
        bootstrap.content.textContent = JSON.stringify({
            document: nestedDoc,
            manifest,
            editorContextToken: 'hosted-fold',
            hosted: {
                depth: 1,
                entryFieldUid: 'field',
                parentFieldUid: 'field',
                blockUid: 'parent-fold',
                placementUid: 'placement-fold',
                nestedFieldUid: 'field',
            },
            initialFieldLayouts: [],
        });
        editor.append(input, bootstrap);
        host.append(editor);
        form.append(host);
    }, { document: minimalDocument, manifest: editorManifest });

    await expect(page.locator('#hosted-fold .ProseMirror')).toHaveCount(1);

    const fold = await page.evaluate(() => {
        const editor = document.querySelector('#hosted-fold') as any;
        const input = editor.querySelector('input[data-vizy-document]') as HTMLInputElement;
        let notified = 0;
        editor.addEventListener('input', () => {
            notified += 1;
        });
        editor.editor.commands.insertContent(' fold');
        const json = JSON.parse(editor.flush('serialize'));
        input.value = JSON.stringify(json);
        editor.dispatchEvent(new Event('input', { bubbles: true }));
        return {
            text: editor.editor.getText(),
            inputHasFold: input.value.includes('fold'),
            notified,
        };
    });

    expect(fold.text).toContain('fold');
    expect(fold.inputHasFold).toBe(true);
    expect(fold.notified).toBeGreaterThan(0);
});

test('keyboard arrows, Backspace, and malformed opaque paste stay harness-safe', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [
            { type: 'paragraph', content: [{ type: 'text', text: 'Race' }] },
            leafBlock('block'),
        ],
    });
    await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setTextSelection(5);
        editor.view.focus();
    });
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.type('X');
    await page.keyboard.press('Backspace');
    const raced = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        const before = editor.getJSON();
        const bad = new DataTransfer();
        bad.setData('application/x-vizy-opaque-slice+json', '{not-json');
        const rejections: unknown[] = [];
        editor.view.dom.addEventListener('vizy-clipboard-rejected', (event: Event) => {
            rejections.push((event as CustomEvent).detail);
        });
        const pasteBad = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(pasteBad, 'clipboardData', { value: bad });
        editor.view.dom.dispatchEvent(pasteBad);
        return {
            before,
            after: editor.getJSON(),
            rejections,
        };
    });
    expect(raced.before.content[0].content).toEqual([{ type: 'text', text: 'Race' }]);
    expect(raced.after).toEqual(raced.before);
    expect(raced.rejections.length).toBeGreaterThanOrEqual(1);
});

test('edit then revert restores the accepted persisted baseline without dirty state', async ({ page }) => {
    await mount(page, {
        type: 'doc',
        attrs: { schemaVersion: 2 },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Baseline' }] }],
    });
    const outcome = await page.evaluate(() => {
        const element = document.querySelector('vizy-editor') as any;
        element.editor.commands.insertContent(' dirty');
        const dirty = element.isDirty === true || element.editor.getText().includes('dirty');
        const baseline = {
            type: 'doc',
            attrs: { schemaVersion: 2 },
            content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Baseline' }] }],
        };
        const submission = element.beginSubmission();
        element.acceptServerResult({
            requestKind: 'autosave',
            submittedClientRevision: submission.clientRevision,
            canonicalDocument: baseline,
            success: true,
            finalizationStatus: 'complete',
            retryToken: null,
        }, submission.generation);
        return {
            dirty,
            afterRevertDirty: element.isDirty,
            fullySaved: element.fullySaved,
            text: element.editor.getText(),
        };
    });
    expect(outcome.dirty).toBe(true);
    expect(outcome.afterRevertDirty).toBe(false);
    expect(outcome.fullySaved).toBe(true);
    expect(outcome.text).toContain('Baseline');
    expect(outcome.text).not.toContain('dirty');
});


test('stored embed content cannot create executable CP markup', async ({ page }) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: [
            { type: 'mediaEmbed', attrs: {
                url: 'https://example.com/legacy',
                data: { html: '<img src="invalid" onerror="window.__vizyXss = true"><iframe srcdoc="unsafe"></iframe>' },
            } },
            { type: 'iframe', attrs: { url: 'javascript:window.parent.__vizyXss = true' } },
            { type: 'iframe', attrs: { url: 'https://example.com/frame' } },
            { type: 'paragraph', content: [{ type: 'text', text: 'Unsafe link', marks: [{ type: 'link', attrs: { type: 'url', value: 'javascript:alert(1)' } }] }] },
        ],
    }, { manifest: {
        ...editorManifest,
        enabledNodes: [...editorManifest.enabledNodes, 'iframe', 'mediaEmbed'],
        enabledMarks: [...editorManifest.enabledMarks, 'link'],
        modules: [...editorManifest.modules, 'vizy/core/node/iframe', 'vizy/core/node/mediaEmbed', 'vizy/core/mark/link'],
    } });
    await expect(page.locator('.ProseMirror [onerror], .ProseMirror [srcdoc]')).toHaveCount(0);
    await expect(page.locator('.ProseMirror iframe')).toHaveCount(1);
    await expect(page.locator('.ProseMirror iframe')).toHaveAttribute('sandbox', 'allow-scripts');
    await expect(page.locator('.ProseMirror a')).toHaveAttribute('href', '#');
    expect(await page.evaluate(() => (window as any).__vizyXss)).toBeUndefined();
});

// Exercise normal documents beyond private clipboard byte, node, and width limits.
test('large rich-text document edits stay within a responsive transaction budget', { tag: '@performance' }, async ({ page }, testInfo) => {
    await mount(page, {
        type: 'doc', attrs: { schemaVersion: 2 }, content: Array.from({ length: 4000 }, (_, index) => ({
            type: 'paragraph', content: [{ type: 'text', text: `Paragraph ${index} with rich text.` }],
        })),
    });
    const timings = await page.evaluate(() => {
        const editor = (document.querySelector('vizy-editor') as any).editor;
        editor.commands.setTextSelection(1);
        const durations: number[] = [];
        for (let index = 0; index < 20; index++) {
            const start = performance.now();
            editor.commands.insertContent('x');
            durations.push(performance.now() - start);
        }
        return durations.sort((a, b) => a - b);
    });
    await testInfo.attach('large-document-edit-timings', { body: JSON.stringify({ paragraphs: 4000, timings }), contentType: 'application/json' });
    // Generous cross-browser ceiling; actual timings are retained for review.
    expect(timings[18]).toBeLessThan(200);
    await expect(page.locator('.ProseMirror p')).toHaveCount(4000);
    await expect(page.locator('.ProseMirror p').first()).toHaveText('x'.repeat(20) + 'Paragraph 0 with rich text.');
    await expect(page.locator('.ProseMirror p').last()).toHaveText('Paragraph 3999 with rich text.');
    const saved = await page.evaluate(() => JSON.parse((document.querySelector('vizy-editor') as any).flush('submit')));
    expect(JSON.stringify(saved).length).toBeGreaterThan(256_000);
    await mount(page, saved);
    await expect(page.locator('.ProseMirror p')).toHaveCount(4000);
    await expect(page.locator('.ProseMirror p').first()).toHaveText('x'.repeat(20) + 'Paragraph 0 with rich text.');
    await expect(page.locator('.ProseMirror p').last()).toHaveText('Paragraph 3999 with rich text.');

});
