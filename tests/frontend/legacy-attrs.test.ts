import { afterEach, describe, expect, it } from 'vitest';
import { Editor, getSchema } from '@tiptap/core';
import { EditorState } from '@tiptap/pm/state';
import type { Schema } from '@tiptap/pm/model';
import cases from '../Fixtures/vizy3-normalization.json';
import { BlockUiStateRegistry, FieldHostRegistry } from '../../src/web/assets/field/src/ts/registries';
import { createEditorExtensions } from '../../src/web/assets/field/src/ts/editor-schema';
import { createInsertionRegistry } from '../../src/web/assets/field/src/ts/insertion/registry';
import { adaptCanonicalForEditor, restoreCanonicalFromEditor } from '../../src/web/assets/field/src/ts/transport/opaque';
import type { CanonicalNode, EditorManifest } from '../../src/web/assets/field/src/ts/types';
import { nodeViewServices } from './support/node-view-services';

const ASSET_UID = '22222222-2222-4222-8222-222222222222';
const NODES = ['paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList', 'listItem', 'image', 'mediaEmbed', 'table', 'tableRow', 'tableCell', 'tableHeader'];
const MARKS = ['bold', 'italic', 'link'];
const editors: Editor[] = [];

afterEach(() => editors.splice(0).forEach((editor) => editor.destroy()));

function manifest(): EditorManifest {
    return {
        manifestVersion: 1,
        uid: 'request',
        revision: '1:test',
        hash: 'test',
        registryRevision: 'registry',
        schemaRevision: 'schema',
        enabledNodes: NODES,
        enabledMarks: MARKS,
        internalNodes: ['doc', 'text', 'tableRow', 'tableCell', 'tableHeader'],
        modules: [
            ...['doc', 'text', ...NODES].map((name) => `vizy/core/node/${name}`),
            ...MARKS.map((name) => `vizy/core/mark/${name}`),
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

/** The production editor schema, optionally without some extensions. */
function productionSchema(without: string[] = []): Schema {
    const extensions = createEditorExtensions(manifest(), () => ({}) as never);

    return getSchema(extensions.filter((extension) => !without.includes(extension.name)));
}

function makeEditor(content: CanonicalNode): Editor {
    const ui = new BlockUiStateRegistry();
    const hosts = new FieldHostRegistry();
    const editorManifest = manifest();
    let editor!: Editor;
    let insertion!: ReturnType<typeof createInsertionRegistry>;
    editor = new Editor({
        element: document.createElement('div'),
        extensions: createEditorExtensions(editorManifest, () => nodeViewServices({ editor, manifest: editorManifest, ui, hosts, insertion })),
        content,
    });
    insertion = createInsertionRegistry({ editor, manifest: editorManifest, documentRevision: () => 0, createUid: () => crypto.randomUUID() }, 'test', []);
    editors.push(editor);

    return editor;
}

const published = (editor: Editor): CanonicalNode => restoreCanonicalFromEditor(editor.getJSON() as CanonicalNode);

function adapt(document: CanonicalNode, schema: Schema): CanonicalNode {
    return adaptCanonicalForEditor(document, schema, { nodes: [...NODES, 'doc', 'text'], marks: MARKS });
}

/** What the editor publishes for a document, as it builds it with `nodeFromJSON()`. */
function roundTrip(document: CanonicalNode, schema: Schema): CanonicalNode {
    return restoreCanonicalFromEditor(schema.nodeFromJSON(adapt(document, schema)).toJSON() as CanonicalNode);
}

const doc = (content: CanonicalNode[]): CanonicalNode => ({ type: 'doc', attrs: { schemaVersion: 2 }, content });
const text = (value: string, marks?: CanonicalNode['marks']): CanonicalNode => (marks ? { type: 'text', text: value, marks } : { type: 'text', text: value });

// Upgraded Vizy 3 content: custom formatting attributes, an image transform and a cell colwidth.
const legacy = doc([
    { type: 'paragraph', attrs: { class: 'lead-text', 'data-x': '1', textAlign: 'center' }, content: [text('Lead paragraph')] },
    { type: 'heading', attrs: { level: 2, class: 'h-feature' }, content: [text('Feature')] },
    { type: 'paragraph', content: [text('Some '), text('better bold', [{ type: 'bold', attrs: { class: 'font-bold', 'data-bold': true } }]), text(' text')] },
    { type: 'image', attrs: { assetUid: ASSET_UID, siteMode: 'current', altMode: 'asset', alt: '', title: '', size: 'default', transform: 'large' } },
    {
        type: 'table',
        attrs: { columnWidths: [500, 500] },
        content: [{
            type: 'tableRow',
            content: [
                { type: 'tableCell', attrs: { colspan: 1, rowspan: 1, colwidth: [120] }, content: [{ type: 'paragraph', content: [text('A')] }] },
                { type: 'tableCell', attrs: { colspan: 1, rowspan: 1 }, content: [{ type: 'paragraph', content: [text('B')] }] },
            ],
        }],
    },
]);

// Ordinary content with no attributes outside the editor schema.
const ordinary: CanonicalNode[] = [
    doc([
        { type: 'paragraph', attrs: { textAlign: 'center' }, content: [text('Centred '), text('bold', [{ type: 'bold' }]), text(' and '), text('italic', [{ type: 'italic' }])] },
        { type: 'heading', attrs: { level: 3 }, content: [text('Heading')] },
        { type: 'blockquote', content: [{ type: 'paragraph', content: [text('Quote')] }] },
        { type: 'bulletList', content: [{ type: 'listItem', content: [{ type: 'paragraph', content: [text('Item')] }] }] },
        { type: 'image', attrs: { assetUid: ASSET_UID, siteMode: 'current', altMode: 'custom', alt: 'Alt', title: 'Title', size: 'large' } },
        {
            type: 'table',
            attrs: { columnWidths: [300, 700] },
            content: [{
                type: 'tableRow',
                content: [
                    { type: 'tableHeader', attrs: { colspan: 1, rowspan: 1 }, content: [{ type: 'paragraph', content: [text('H')] }] },
                    { type: 'tableCell', attrs: { colspan: 1, rowspan: 1 }, content: [{ type: 'paragraph', content: [text('C')] }] },
                ],
            }],
        },
    ]),
    ...cases.map(({ expected }) => doc(expected as CanonicalNode[])),
];

describe('stored attributes the editor schema does not declare', () => {
    it('keep upgraded Vizy 3 classes, data attributes, image transforms and cell widths through the editor', () => {
        expect(roundTrip(legacy, productionSchema())).toEqual(legacy);
    });

    it('keep them when the author edits the field', () => {
        const schema = productionSchema();
        const state = EditorState.create({ schema, doc: schema.nodeFromJSON(adapt(legacy, schema)) });
        const edited = state.apply(state.tr.insertText('Z', 1)).doc;
        const restored = restoreCanonicalFromEditor(edited.toJSON() as CanonicalNode);
        const expected = structuredClone(legacy);
        expected.content![0].content = [text('ZLead paragraph')];

        expect(restored).toEqual(expected);
    });

    it('go with a mark the author removes', () => {
        const schema = productionSchema();
        const state = EditorState.create({ schema, doc: schema.nodeFromJSON(adapt(legacy, schema)) });
        const edited = state.apply(state.tr.removeMark(0, state.doc.content.size, schema.marks.bold)).doc;
        const restored = restoreCanonicalFromEditor(edited.toJSON() as CanonicalNode);

        expect(restored.content![2]).toEqual({ type: 'paragraph', content: [text('Some better bold text')] });
    });

    it('are not copied onto a paragraph split from a legacy one', () => {
        const editor = makeEditor(adapt(legacy, productionSchema()));

        editor.commands.setTextSelection(1 + 'Lead paragraph'.length);
        editor.commands.splitBlock();
        editor.commands.insertContent('New');
        const restored = published(editor);

        expect(restored.content![0].attrs).toEqual(legacy.content![0].attrs);
        expect(restored.content![1]).toEqual({ type: 'paragraph', attrs: { textAlign: 'center' }, content: [text('New')] });
    });

    it('stay with the original text when a legacy paragraph is split at its start or in the middle', () => {
        const { textAlign: _textAlign, ...classes } = legacy.content![0].attrs!;
        const start = makeEditor(adapt(legacy, productionSchema()));
        start.commands.setTextSelection(1);
        start.commands.splitBlock();
        const atStart = published(start);

        expect(atStart.content![0]).toEqual({ type: 'paragraph', attrs: { textAlign: 'center' } });
        expect(atStart.content![1]).toEqual(legacy.content![0]);

        const middle = makeEditor(adapt(legacy, productionSchema()));
        middle.commands.setTextSelection(1 + 'Lead'.length);
        middle.commands.splitBlock();
        const inMiddle = published(middle);

        expect(inMiddle.content![0]).toEqual({ type: 'paragraph', attrs: { ...classes, textAlign: 'center' }, content: [text('Lead')] });
        expect(inMiddle.content![1]).toEqual({ type: 'paragraph', attrs: { textAlign: 'center' }, content: [text(' paragraph')] });
    });

    it('are limited to classes, data attributes, image transforms and cell widths', () => {
        // Vizy 4.1 dropped every attribute the editor doesn't declare on the first edit. Only
        // what Vizy 3 formatting and images stored is carried now.
        const stored = doc([
            { type: 'paragraph', attrs: { class: 'lead', style: 'color:red', onclick: 'alert(1)', vizyLegacyAttrs: { style: 'position:fixed' } }, content: [text('Styled', [{ type: 'bold', attrs: { 'data-x': '1', style: 'color:red' } }])] },
            { type: 'image', attrs: { assetUid: ASSET_UID, siteMode: 'current', altMode: 'asset', size: 'default', transform: 'large', style: 'border:0' } },
        ]);

        expect(roundTrip(stored, productionSchema())).toEqual(doc([
            { type: 'paragraph', attrs: { class: 'lead' }, content: [text('Styled', [{ type: 'bold', attrs: { 'data-x': '1' } }])] },
            { type: 'image', attrs: { assetUid: ASSET_UID, siteMode: 'current', altMode: 'asset', size: 'default', transform: 'large' } },
        ]));
    });

    it('never override what the editor holds', () => {
        const restored = restoreCanonicalFromEditor(doc([{
            type: 'paragraph',
            attrs: { textAlign: 'left', vizyLegacyAttrs: { textAlign: 'right', class: 'lead' } },
            content: [text('Linked', [
                { type: 'link', attrs: { type: 'url', value: 'https://example.test/', class: 'real' } },
                { type: 'vizyLegacyMarkAttrs', attrs: { markType: 'link', legacyAttrs: { class: 'injected', 'data-x': '1' } } },
            ])],
        }]));

        expect(restored.content![0].attrs).toEqual({ textAlign: 'left', class: 'lead' });
        expect(restored.content![0].content![0].marks![0].attrs).toMatchObject({ class: 'real', 'data-x': '1' });
    });

    it('are stripped from pasted private Vizy content', () => {
        const editor = makeEditor(doc([{ type: 'paragraph' }]));
        const data = new DataTransfer();
        data.setData('application/x-vizy-opaque-slice+json', JSON.stringify({
            content: [{
                type: 'paragraph',
                attrs: { vizyLegacyAttrs: { style: 'position:fixed;inset:0' } },
                content: [text('Pasted', [
                    { type: 'bold' },
                    { type: 'vizyLegacyMarkAttrs', attrs: { markType: 'bold', legacyAttrs: { style: 'color:red', class: 'x' } } },
                ])],
            }],
            openStart: 0,
            openEnd: 0,
        }));
        const event = new ClipboardEvent('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', { value: data });
        editor.view.dom.dispatchEvent(event);

        const json = JSON.stringify(editor.getJSON());
        expect(editor.getText()).toContain('Pasted');
        expect(json).not.toContain('position:fixed');
        expect(json).not.toContain('vizyLegacyMarkAttrs');
        expect(JSON.stringify(published(editor))).not.toContain('style');
    });

    it.each(ordinary.map((document, index) => [index, document] as const))('leave ordinary content unchanged (%i)', (_index, document) => {
        const withLegacy = productionSchema();
        const withoutLegacy = productionSchema(['vizyLegacyAttributes', 'vizyLegacyMarkAttrs']);

        expect(JSON.stringify(adapt(document, withLegacy))).not.toContain('vizyLegacyAttrs');
        expect(roundTrip(document, withLegacy)).toEqual(roundTrip(document, withoutLegacy));

        // An edit publishes the same document either way.
        const edited = [withLegacy, withoutLegacy].map((schema) => {
            const state = EditorState.create({ schema, doc: schema.nodeFromJSON(adapt(document, schema)) });
            const position = state.doc.firstChild?.isTextblock ? 1 : 0;
            return restoreCanonicalFromEditor(state.apply(state.tr.insertText('Z', position)).doc.toJSON() as CanonicalNode);
        });
        expect(edited[0]).toEqual(edited[1]);
    });
});
