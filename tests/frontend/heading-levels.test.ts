import { afterEach, describe, expect, it } from 'vitest';
import { Editor } from '@tiptap/core';
import { createEditorExtensions } from '../../src/web/assets/field/src/ts/editor-schema';
import { restoreCanonicalFromEditor } from '../../src/web/assets/field/src/ts/transport/opaque';
import type { CanonicalNode, EditorManifest } from '../../src/web/assets/field/src/ts/types';

const editors: Editor[] = [];

afterEach(() => editors.splice(0).forEach((editor) => editor.destroy()));

function manifest(headingLevels: number[]): EditorManifest {
    return {
        manifestVersion: 1,
        uid: 'request',
        revision: 'test',
        hash: 'test',
        registryRevision: 'registry',
        schemaRevision: 'schema',
        enabledNodes: ['paragraph', 'heading'],
        enabledMarks: ['bold'],
        internalNodes: ['doc', 'text'],
        modules: ['vizy/core/node/doc', 'vizy/core/node/text', 'vizy/core/node/paragraph', 'vizy/core/node/heading', 'vizy/core/mark/bold'],
        headingLevels,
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

function editorFor(headingLevels: number[], content: CanonicalNode[]): Editor {
    const editor = new Editor({
        element: document.createElement('div'),
        extensions: createEditorExtensions(manifest(headingLevels), () => {
            throw new Error('servicesNotUsed');
        }),
        content: { type: 'doc', attrs: { schemaVersion: 2 }, content },
    });
    editors.push(editor);
    return editor;
}

const heading = (level: number, text: string): CanonicalNode => ({ type: 'heading', attrs: { level }, content: [{ type: 'text', text }] });

describe('headings at a level the Editor Config no longer allows', () => {
    it('are drawn at their stored level', () => {
        const editor = editorFor([2, 3], [heading(1, 'Welcom to our site'), heading(2, 'Section')]);

        expect(editor.view.dom.querySelector('h1')?.textContent).toBe('Welcom to our site');
        expect(editor.view.dom.querySelector('h2')?.textContent).toBe('Section');

        editor.commands.insertContentAt(7, 'e');
        const saved = restoreCanonicalFromEditor(editor.getJSON() as CanonicalNode).content![0];
        expect(saved.attrs).toMatchObject({ level: 1 });
        expect(saved.content![0].text).toBe('Welcome to our site');
    });

    it('still can’t be added by the author', () => {
        const editor = editorFor([2, 3], [{ type: 'paragraph', content: [{ type: 'text', text: 'Body' }] }]);

        expect(editor.commands.setHeading({ level: 1 })).toBe(false);

        editor.view.pasteHTML('<h1>Pasted</h1>');
        const content = restoreCanonicalFromEditor(editor.getJSON() as CanonicalNode).content ?? [];
        expect(content.some((node) => node.type === 'heading' && node.attrs?.level === 1)).toBe(false);
        expect(editor.getText()).toContain('Pasted');
    });
});
