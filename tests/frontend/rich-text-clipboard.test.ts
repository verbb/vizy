import { afterEach, describe, expect, it } from 'vitest';
import { Editor, getSchema } from '@tiptap/core';
import { BlockUiStateRegistry, FieldHostRegistry } from '../../src/web/assets/field/src/ts/registries';
import { createEditorExtensions } from '../../src/web/assets/field/src/ts/editor-schema';
import { createInsertionRegistry } from '../../src/web/assets/field/src/ts/insertion/registry';
import { OPAQUE_CLIPBOARD_MIME, adaptCanonicalForEditor, restoreCanonicalFromEditor } from '../../src/web/assets/field/src/ts/transport/opaque';
import type { CanonicalNode, EditorManifest, JsonValue } from '../../src/web/assets/field/src/ts/types';
import { nodeViewServices } from './support/node-view-services';

const ENTRY_UID = '11111111-1111-4111-8111-111111111111';
const ASSET_UID = '22222222-2222-4222-8222-222222222222';
const IMAGE_UID = '33333333-3333-4333-8333-333333333333';
const NODES = ['paragraph', 'heading', 'bulletList', 'listItem', 'image'];
const MARKS = ['bold', 'italic', 'link'];
const editors: Editor[] = [];

afterEach(() => editors.splice(0).forEach((editor) => editor.destroy()));

function manifest(nodes = NODES, marks = MARKS): EditorManifest {
    return {
        manifestVersion: 1,
        uid: 'request',
        revision: '1:test',
        hash: 'test',
        registryRevision: 'registry',
        schemaRevision: 'schema',
        enabledNodes: nodes,
        enabledMarks: marks,
        internalNodes: ['doc', 'text'],
        modules: [
            ...['doc', 'text', ...nodes].map((name) => `vizy/core/node/${name}`),
            ...marks.map((name) => `vizy/core/mark/${name}`),
        ],
        toolbar: { controls: [] },
        bubble: { controls: [] },
        field: {
            fieldUid: 'field',
            rootContentType: 'rich',
            blockTypePickerGroups: [],
            allowedBlockTypeUids: [],
            insertableBlockTypeUids: [],
            minBlocks: null,
            maxBlocks: null,
        },
        blockTypes: {},
        insertionItems: [],
    };
}

function makeEditor(content: CanonicalNode, nodes = NODES, marks = MARKS): Editor {
    const ui = new BlockUiStateRegistry();
    const hosts = new FieldHostRegistry();
    const editorManifest = manifest(nodes, marks);
    let editor!: Editor;
    let insertion!: ReturnType<typeof createInsertionRegistry>;
    const extensions = createEditorExtensions(editorManifest, () => nodeViewServices({ editor, manifest: editorManifest, ui, hosts, insertion }));
    editor = new Editor({
        element: document.createElement('div'),
        extensions,
        // Stored content reaches the editor through the same adapter as a field load.
        content: adaptCanonicalForEditor(content, getSchema(extensions), { nodes: [...nodes, 'doc', 'text'], marks }),
    });
    insertion = createInsertionRegistry({ editor, manifest: editorManifest, documentRevision: () => 0, createUid: () => crypto.randomUUID() }, 'test', []);
    editors.push(editor);

    return editor;
}

const published = (editor: Editor): CanonicalNode => restoreCanonicalFromEditor(editor.getJSON() as CanonicalNode);
const doc = (content: CanonicalNode[]): CanonicalNode => ({ type: 'doc', attrs: { schemaVersion: 2 }, content });
const text = (value: string, marks?: CanonicalNode['marks']): CanonicalNode => (marks ? { type: 'text', text: value, marks } : { type: 'text', text: value });
const link = (attrs: Record<string, JsonValue>) => ({ type: 'link', attrs });

const source = doc([
    {
        type: 'paragraph',
        content: [
            text('See the '),
            text('pricing page', [link({ type: 'entry', targetUid: ENTRY_UID, siteMode: 'current', suffix: '#plans' })]),
            text(', the '),
            text('docs site', [link({ type: 'url', value: 'https://example.test/docs', newWindow: true })]),
            text(' and the '),
            text('brochure', [link({ type: 'asset', targetUid: ASSET_UID, siteMode: 'current' })]),
            text('.'),
        ],
    },
    { type: 'image', attrs: { assetUid: IMAGE_UID, siteMode: 'current', altMode: 'custom', alt: 'Team', title: null, size: 'default', imageUid: IMAGE_UID } },
    { type: 'paragraph', content: [text('Tail paragraph.')] },
]);

function clipboardEvent(type: 'copy' | 'cut' | 'paste', data = new DataTransfer()): { event: ClipboardEvent; data: DataTransfer } {
    const event = new ClipboardEvent(type, { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'clipboardData', { value: data });

    return { event, data };
}

/** Copies or cuts the editor's whole content, as selecting everything and pressing Cmd+C or Cmd+X does. */
function copyAll(editor: Editor, operation: 'copy' | 'cut' = 'copy'): DataTransfer {
    editor.commands.selectAll();
    const { event, data } = clipboardEvent(operation);
    editor.view.dom.dispatchEvent(event);

    return data;
}

function paste(editor: Editor, data: DataTransfer): void {
    editor.commands.focus('end');
    editor.view.dom.dispatchEvent(clipboardEvent('paste', data).event);
}

function linkAttrs(document: CanonicalNode): Array<Record<string, unknown>> {
    const found: Array<Record<string, unknown>> = [];
    const walk = (node: CanonicalNode): void => {
        node.marks?.forEach((mark) => mark.type === 'link' && found.push(mark.attrs as Record<string, unknown>));
        node.content?.forEach(walk);
    };
    walk(document);

    return found;
}

function images(document: CanonicalNode): CanonicalNode[] {
    return (document.content ?? []).filter((node) => node.type === 'image');
}

describe('copying and pasting rich text between Vizy fields', () => {
    it.each(['copy', 'cut'] as const)('keeps element links, new-window links and images on %s and paste', (operation) => {
        const from = makeEditor(source);
        const data = copyAll(from, operation);
        const to = operation === 'cut' ? from : makeEditor(doc([{ type: 'paragraph' }]));

        if (operation === 'cut') expect(from.getText()).not.toContain('pricing page');

        paste(to, data);
        const pasted = published(to);

        expect(to.getText()).toContain('See the pricing page, the docs site and the brochure.');
        expect(linkAttrs(pasted)).toEqual([
            expect.objectContaining({ type: 'entry', targetUid: ENTRY_UID, suffix: '#plans' }),
            expect.objectContaining({ type: 'url', value: 'https://example.test/docs', newWindow: true }),
            expect.objectContaining({ type: 'asset', targetUid: ASSET_UID }),
        ]);
        expect(images(pasted)).toEqual([
            expect.objectContaining({ attrs: expect.objectContaining({ assetUid: IMAGE_UID, altMode: 'custom', alt: 'Team' }) }),
        ]);
        expect(data.getData(OPAQUE_CLIPBOARD_MIME)).not.toBe('');
    });

    it('gives a pasted copy its own image identity', () => {
        const editor = makeEditor(source);
        paste(editor, copyAll(editor));

        const uids = images(published(editor)).map((image) => image.attrs?.imageUid);
        expect(uids).toHaveLength(2);
        expect(new Set(uids).size).toBe(2);
    });

    it('still puts readable text and HTML on the clipboard for other apps', () => {
        const data = copyAll(makeEditor(source));

        expect(data.getData('text/plain')).toContain('See the pricing page, the docs site and the brochure.');
        expect(data.getData('text/plain')).toContain('Tail paragraph.');
        expect(data.getData('text/html')).toContain('https://example.test/docs');
    });

    it('leaves text with only ordinary links on the browser’s own clipboard', () => {
        const data = copyAll(makeEditor(doc([{
            type: 'paragraph',
            content: [text('Read '), text('the docs', [link({ type: 'url', value: 'https://example.test/docs' }), { type: 'bold' }])],
        }])));

        expect(data.getData(OPAQUE_CLIPBOARD_MIME)).toBe('');
        expect(data.getData('text/html')).toContain('https://example.test/docs');
    });

    it('pastes the HTML copy into a field without images or links', () => {
        const data = copyAll(makeEditor(source));
        const rejected: string[] = [];
        const to = makeEditor(doc([{ type: 'paragraph' }]), ['paragraph'], ['bold']);
        to.view.dom.addEventListener('vizy-clipboard-rejected', (event) => {
            rejected.push((event as CustomEvent<{ code: string }>).detail.code);
        });

        paste(to, data);

        expect(rejected).toEqual([]);
        expect(to.getText()).toContain('See the pricing page, the docs site and the brochure.');
        expect(to.getText()).toContain('Tail paragraph.');
        expect(JSON.stringify(published(to))).not.toContain(IMAGE_UID);
    });

    it('still keeps element links out of pasted HTML', () => {
        const to = makeEditor(doc([{ type: 'paragraph' }]));
        const data = new DataTransfer();
        data.setData('text/html', `<p><a href="#vizy-link:entry:${ENTRY_UID}" data-vizy-link-type="entry">Forged</a> and <a href="https://example.test" target="_blank">site</a></p>`);
        data.setData('text/plain', 'Forged and site');

        paste(to, data);

        expect(to.getText()).toContain('Forged');
        expect(JSON.stringify(published(to))).not.toContain(ENTRY_UID);
    });

    it('strips stored Vizy 3 attributes from copied rich text', () => {
        const from = makeEditor(doc([
            { type: 'paragraph', attrs: { class: 'lead-text', 'data-x': '1' }, content: [text('Lead with '), text('an entry', [link({ type: 'entry', targetUid: ENTRY_UID })])] },
            { type: 'paragraph', content: [text('Second', [{ type: 'bold', attrs: { class: 'font-bold' } }])] },
        ]));
        const to = makeEditor(doc([{ type: 'paragraph' }]));
        expect(JSON.stringify(from.getJSON())).toContain('lead-text');

        paste(to, copyAll(from));

        expect(linkAttrs(published(to))).toEqual([expect.objectContaining({ targetUid: ENTRY_UID })]);
        expect(to.getText()).toContain('Second');
        expect(JSON.stringify(to.getJSON())).not.toContain('lead-text');
        expect(JSON.stringify(to.getJSON())).not.toContain('vizyLegacyMarkAttrs');
        expect(JSON.stringify(published(to))).not.toMatch(/lead-text|data-x|font-bold/);
    });
});
