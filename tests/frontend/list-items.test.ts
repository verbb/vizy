import { afterEach, describe, expect, it } from 'vitest';
import { Editor } from '@tiptap/core';
import { createEditorExtensions } from '../../src/web/assets/field/src/ts/editor-schema';
import { restoreCanonicalFromEditor } from '../../src/web/assets/field/src/ts/transport/opaque';
import type { EditorManifest } from '../../src/web/assets/field/src/ts/types';
import cases from '../Fixtures/list-items.json';

// ListItemRenderingTest.php renders the same cases, so this checks the editor against the HTML
// that Vizy outputs. TipTap can't edit a list item without a leading paragraph.
const NODES = ['paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList', 'hardBreak', 'table'];
const INTERNAL = ['doc', 'text', 'listItem', 'tableRow', 'tableCell', 'tableHeader'];
const MARKS = ['bold', 'italic'];

const manifest: EditorManifest = {
    manifestVersion: 1,
    uid: 'list-items',
    revision: 'test',
    hash: 'test',
    registryRevision: 'registry',
    schemaRevision: 'schema',
    enabledNodes: NODES,
    enabledMarks: MARKS,
    internalNodes: INTERNAL,
    modules: [
        ...[...INTERNAL, ...NODES].map((name) => `vizy/core/node/${name}`),
        ...MARKS.map((name) => `vizy/core/mark/${name}`),
    ],
    headingLevels: [2],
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

const editors: Editor[] = [];

function editorFor(content: unknown): Editor {
    const editor = new Editor({
        extensions: createEditorExtensions(manifest, () => {
            throw new Error('servicesNotUsed');
        }),
        content: content as never,
    });
    editors.push(editor);
    return editor;
}

const doc = (content: unknown) => ({ type: 'doc', attrs: { schemaVersion: 2 }, content });

/** The nodes the editor would post, without the column widths it works out for a table. */
function saved(editor: Editor): unknown {
    const { content } = restoreCanonicalFromEditor(editor.getJSON() as never);
    return JSON.parse(JSON.stringify(content, (key, value) => key === 'attrs' && value && 'columnWidths' in value ? undefined : value));
}

function expectEditableLists(editor: Editor): void {
    expect(() => editor.state.doc.check()).not.toThrow();
    let items = 0;
    editor.state.doc.descendants((node) => {
        expect(node.type.name).not.toMatch(/^unsupported/);
        if (node.type.name !== 'listItem') return;
        items++;
        expect(node.firstChild?.type.name).toBe('paragraph');
        // The error reported in #351 came from this call on a list item with bare text.
        for (let index = 0; index <= node.childCount; index++) node.contentMatchAt(index);
    });
    expect(items).toBeGreaterThan(0);
}

afterEach(() => editors.splice(0).forEach((editor) => editor.destroy()));

describe.each(cases)('list items: $name', ({ content, html, parsesBack }) => {
    it('opens the stored content as editable list items', () => {
        expectEditableLists(editorFor(doc(content)));
    });

    it('stays editable after typing in every item and undoing it', () => {
        const editor = editorFor(doc(content));
        const before = saved(editor);
        const positions: number[] = [];
        editor.state.doc.descendants((node, pos) => {
            if (node.type.name === 'listItem') positions.push(pos + 2);
        });
        // Work backwards so earlier positions stay correct.
        for (const position of positions.reverse()) editor.chain().setTextSelection(position).insertContent('x').run();
        expectEditableLists(editor);
        while (editor.can().undo()) editor.commands.undo();
        expectEditableLists(editor);
        expect(saved(editor)).toEqual(before);
    });

    it('restores the paragraphs when the rendered HTML is set or pasted', () => {
        const fromHtml = editorFor(html);
        expectEditableLists(fromHtml);

        const pasted = editorFor(doc([{ type: 'paragraph' }]));
        pasted.view.pasteHTML(html);
        expectEditableLists(pasted);

        if (!parsesBack) return;
        const stored = saved(editorFor(doc(content)));
        expect(saved(fromHtml)).toEqual(stored);
        expect(saved(pasted)).toEqual(stored);
    });
});
