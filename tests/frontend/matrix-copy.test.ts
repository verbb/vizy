import { afterEach, describe, expect, it } from 'vitest';
import { Editor } from '@tiptap/core';
import { undoDepth } from '@tiptap/pm/history';
import { duplicateBlock, findBlockPosition } from '../../src/web/assets/field/src/ts/blocks/actions';
import { createEditorExtensions } from '../../src/web/assets/field/src/ts/editor-schema';
import {
    captureAnchoredMatrixSlots,
    MatrixCopyError,
    readMatrixForCopy,
    readMatrixWidgetForCopy,
    type CopyHostAccess,
    type HostedAncestor,
    type MatrixCopyReader,
} from '../../src/web/assets/field/src/ts/matrix-copy';
import { createInsertionRegistry } from '../../src/web/assets/field/src/ts/insertion/registry';
import { BlockUiStateRegistry, FieldHostRegistry } from '../../src/web/assets/field/src/ts/registries';
import { OPAQUE_CLIPBOARD_MIME } from '../../src/web/assets/field/src/ts/transport/opaque';
import { nodeViewServices } from './support/node-view-services';
import type { CanonicalNode, EditorManifest, JsonValue } from '../../src/web/assets/field/src/ts/types';

const editors: Editor[] = [];
afterEach(() => {
    editors.splice(0).forEach((editor) => editor.destroy());
    document.body.replaceChildren();
});

const schema = {
    cards: { fieldSlotKinds: { rows: 'matrix' as const } },
    nested: { fieldSlotKinds: { body: 'hosted' as const } },
};

function testManifest(): EditorManifest {
    return {
        manifestVersion: 1,
        uid: 'request',
        revision: '1:test',
        hash: 'test',
        registryRevision: 'registry',
        schemaRevision: 'schema',
        enabledNodes: ['paragraph', 'vizyBlock'],
        enabledMarks: [],
        internalNodes: ['doc', 'text', 'vizyBlock'],
        modules: [
            'vizy/core/node/doc',
            'vizy/core/node/text',
            'vizy/core/node/paragraph',
            'vizy/core/node/vizyBlock',
        ],
        field: {
            fieldUid: 'field',
            rootContentType: 'rich',
            blockTypePickerGroups: [],
            allowedBlockTypeUids: ['cards'],
            insertableBlockTypeUids: ['cards'],
            minBlocks: null,
            maxBlocks: null,
        },
        blockTypes: {
            cards: { uid: 'cards', name: 'Cards', handle: 'cards', fieldSlotKinds: { rows: 'matrix' } },
        },
        toolbar: { controls: [] },
        bubble: { controls: [] },
        insertionItems: [],
    };
}

/** A row's Vizy field as its editor publishes it, naming the source row. */
function rowBody(blocks: CanonicalNode[] = []): string {
    return JSON.stringify({
        type: 'doc',
        attrs: { schemaVersion: 2, _storageToken: 'source-row-token', _editorId: 'source-row-editor' },
        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Body' }] }, ...blocks],
    });
}

/** The saved rows as Craft's Matrix widget renders them inside the Block. */
function matrixWidget(extra = ''): HTMLElement {
    // The wrapper is the Block's own Matrix field container, as Craft renders it.
    const root = document.createElement('div');
    root.className = 'field';
    root.dataset.type = 'craft\\fields\\Matrix';
    const prefix = 'fields[rows]';
    root.innerHTML = `
        <input name="${prefix}[sortOrder][]" value="row-a">
        <input name="${prefix}[sortOrder][]" value="row-b">
        <input name="${prefix}[entries][uid:row-a][type]" value="row">
        <input name="${prefix}[entries][uid:row-a][fields][text]" value="Row A">
        <input name="${prefix}[entries][uid:row-b][type]" value="row">
        <input name="${prefix}[entries][uid:row-b][fields][text]" value="Row B">
        ${extra}
    `;
    return root;
}

/** A row's Vizy field rendered inside the widget, as Craft posts it. */
function rowBodyInput(blocks: CanonicalNode[] = []): string {
    const value = rowBody(blocks).replace(/"/g, '&quot;');
    return `<input type="hidden" data-vizy-document name="fields[rows][entries][uid:row-a][fields][body]" value="${value}">`;
}

/**
 * A saved Block whose rows live on its MatrixAnchor. PHP serializes the Block
 * without a Matrix slot, and an empty slot map arrives as [].
 */
const savedBlock = (blockUid = 'source'): CanonicalNode => ({
    type: 'vizyBlock',
    attrs: { blockUid, blockTypeUid: 'cards', enabled: true, matrixAnchorUid: 'anchor-1', fieldSlots: [] },
    content: [],
});

const readWidget = (extra = ''): MatrixCopyReader => (_blockUid, _placementUid, { flushed }) => {
    const value = readMatrixWidgetForCopy(matrixWidget(extra), 'craft.matrix');
    return flushed ? undefined : value;
};

const refuse = (code: MatrixCopyError['code']): MatrixCopyReader => () => {
    throw new MatrixCopyError(code);
};

function createHarness(
    read: MatrixCopyReader,
    flush?: (editor: Editor) => void,
    prefetchPastedBlocks?: (slice: unknown) => Promise<(() => void) | void>,
) {
    const manifest = testManifest();
    const ui = new BlockUiStateRegistry();
    const hosts = new FieldHostRegistry();
    let editor!: Editor;
    let insertion!: ReturnType<typeof createInsertionRegistry>;
    const captureForCopy = <T>(input: T): T => captureAnchoredMatrixSlots(input, manifest.blockTypes, read);
    editor = new Editor({
        extensions: createEditorExtensions(manifest, () => nodeViewServices({
            editor,
            manifest,
            ui,
            hosts,
            insertion,
            captureForCopy,
            flushMountedFields: flush ? () => flush(editor) : undefined,
            prefetchPastedBlocks,
        })),
        content: {
            type: 'doc',
            attrs: { schemaVersion: 2 },
            content: [
                savedBlock(),
                { type: 'paragraph', content: [{ type: 'text', text: 'Outro' }] },
            ],
        },
    });
    insertion = createInsertionRegistry(
        { editor, manifest, documentRevision: () => 1, createUid: () => crypto.randomUUID() },
        'matrix-copy-test',
        [],
    );
    editors.push(editor);
    const rejected: Array<{ code: string; operation: string }> = [];
    editor.view.dom.addEventListener('vizy-clipboard-rejected', ((event: CustomEvent<{ code: string; operation: string }>) => {
        rejected.push(event.detail);
    }) as EventListener);
    return { editor, manifest, captureForCopy, rejected };
}

function blocks(editor: Editor): Array<Record<string, any>> {
    return (editor.getJSON().content ?? [])
        .filter((node) => node.type === 'vizyBlock')
        .map((node) => node.attrs as Record<string, any>);
}

function clipboardEvent(type: 'copy' | 'cut' | 'paste', data = new Map<string, string>()) {
    const event = new Event(type, { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'clipboardData', {
        value: {
            get types() { return [...data.keys()]; },
            getData: (format: string) => data.get(format) ?? '',
            setData: (format: string, value: string) => { data.set(format, value); },
        },
    });
    return { event, data };
}

function expectIndependentRows(slot: any): void {
    const entries = Object.values(slot.entries) as Array<Record<string, any>>;
    expect(entries.map((entry) => entry.fields.text)).toEqual(['Row A', 'Row B']);
    expect(slot.sortOrder).toHaveLength(2);
    expect(slot.sortOrder).not.toContain('row-a');
    expect(Object.keys(slot.entries)).toEqual(slot.sortOrder);
}

describe('capturing saved Matrix rows for a copy', () => {
    it('fills an anchored Matrix slot from its widget without changing the source', () => {
        const source = savedBlock();
        const captured = captureAnchoredMatrixSlots(source, schema, readWidget()) as CanonicalNode;
        const slots = captured.attrs?.fieldSlots as Record<string, any>;
        expect(slots.rows.entries['uid:row-a'].fields.text).toBe('Row A');
        expect(slots.rows.sortOrder).toEqual(['row-a', 'row-b']);
        expect(captured.attrs?.matrixAnchorUid).toBe('anchor-1');
        expect(source.attrs?.fieldSlots).toEqual([]);
    });

    it('keeps a flushed Matrix value over the widget, and leaves unsaved Blocks alone', () => {
        const flushed = { entries: { 'row-a': { fields: { text: 'Edited' } } }, sortOrder: ['row-a'] };
        const edited = savedBlock();
        edited.attrs!.fieldSlots = { rows: flushed };
        const unsaved = savedBlock('new');
        unsaved.attrs!.matrixAnchorUid = null;
        const reads: Array<[string, boolean]> = [];
        const captured = captureAnchoredMatrixSlots(
            { type: 'doc', content: [edited, unsaved] } as CanonicalNode,
            schema,
            (blockUid, _placementUid, { flushed: isFlushed }) => {
                reads.push([blockUid, isFlushed]);
                return isFlushed ? undefined : { entries: { other: {} }, sortOrder: ['other'] };
            },
        ) as CanonicalNode;
        expect(captured.content?.[0].attrs?.fieldSlots).toEqual({ rows: flushed });
        expect(captured.content?.[1].attrs?.fieldSlots).toEqual([]);
        // The flushed Block's widget is still checked, for nested content.
        expect(reads).toEqual([['source', true]]);
    });

    it('fills Blocks in hosted Vizy fields, naming the hosted placement', () => {
        const hostedDoc = { type: 'doc', attrs: { schemaVersion: 2 }, content: [savedBlock('hosted-child')] };
        const host: CanonicalNode = {
            type: 'vizyBlock',
            attrs: {
                blockUid: 'host',
                blockTypeUid: 'nested',
                enabled: true,
                // A hosted document is stored as raw JSON in its Block's slot.
                fieldSlots: { body: hostedDoc as unknown as JsonValue },
            },
        };
        const reads: Array<[string, readonly HostedAncestor[]]> = [];
        const widget = readWidget();
        const captured = captureAnchoredMatrixSlots(host, schema, (blockUid, placementUid, context) => {
            reads.push([blockUid, context.ancestors]);
            return widget(blockUid, placementUid, context);
        }) as CanonicalNode;
        const hosted = (captured.attrs?.fieldSlots as Record<string, any>).body.content[0];
        expect(hosted.attrs.fieldSlots.rows.sortOrder).toEqual(['row-a', 'row-b']);
        expect(reads).toEqual([['hosted-child', [{ blockUid: 'host', placementUid: 'body' }]]]);
    });

    it('removes the source row’s storage token and editor ID from a row’s Vizy field', () => {
        const captured = captureAnchoredMatrixSlots(savedBlock(), schema, readWidget(rowBodyInput())) as CanonicalNode;
        const body = JSON.parse((captured.attrs?.fieldSlots as Record<string, any>).rows.entries['uid:row-a'].fields.body);
        expect(body.attrs).toEqual({ schemaVersion: 2 });
        expect(body.content[0].content[0].text).toBe('Body');
    });

    it('refuses rows whose Vizy field holds Blocks with Matrix rows of their own', () => {
        const anchoredInner = savedBlock('inner');
        const unsavedInner: CanonicalNode = {
            type: 'vizyBlock',
            attrs: {
                blockUid: 'inner-new',
                blockTypeUid: 'cards',
                enabled: true,
                fieldSlots: { rows: { entries: { 'new-row': { fields: { text: 'Unsaved' } } }, sortOrder: ['new-row'] } },
            },
        };
        for (const inner of [anchoredInner, unsavedInner]) {
            expect(() => captureAnchoredMatrixSlots(savedBlock(), schema, readWidget(rowBodyInput([inner]))))
                .toThrow(expect.objectContaining({ code: 'matrixNestedContent' }));
        }
        // A flushed value is checked the same way.
        const flushed = savedBlock();
        flushed.attrs!.fieldSlots = {
            rows: { entries: { 'row-a': { fields: { body: rowBody([anchoredInner]) } } }, sortOrder: ['row-a'] },
        };
        expect(() => captureAnchoredMatrixSlots(flushed, schema, () => undefined))
            .toThrow(expect.objectContaining({ code: 'matrixNestedContent' }));
    });

    it('refuses rows that hold a nested Matrix field with entries, however it is shown', () => {
        const cards = '<div data-type="craft\\fields\\Matrix"><div class="card" data-id="91"></div></div>';
        const inline = '<div data-type="craft\\fields\\Matrix">'
            + '<input name="fields[rows][entries][uid:row-a][fields][inner][entries][uid:inner-1][type]" value="inner"></div>';
        for (const extra of [cards, inline]) {
            expect(() => readMatrixWidgetForCopy(matrixWidget(extra), 'craft.matrix'))
                .toThrow(expect.objectContaining({ code: 'matrixNestedContent' }));
        }
        const empty = '<div data-type="craft\\fields\\Matrix"><button type="button">New entry</button></div>';
        expect(readMatrixWidgetForCopy(matrixWidget(empty), 'craft.matrix')).toMatchObject({ sortOrder: ['row-a', 'row-b'] });
        // A nested inline value in a flushed row is refused too.
        const flushed = savedBlock();
        flushed.attrs!.fieldSlots = {
            rows: {
                entries: { 'row-a': { fields: { inner: { entries: { 'uid:inner-1': { type: 'inner' } }, sortOrder: ['inner-1'] } } } },
                sortOrder: ['row-a'],
            },
        };
        expect(() => captureAnchoredMatrixSlots(flushed, schema, () => undefined))
            .toThrow(expect.objectContaining({ code: 'matrixNestedContent' }));
    });
});

describe('copying Blocks with saved Matrix rows', () => {
    it('duplicates a Block whose Matrix rows were not edited with independent copies of them', async () => {
        const { editor, manifest, captureForCopy } = createHarness(readWidget(rowBodyInput()));
        expect(await duplicateBlock(editor, 'source', {
            manifest,
            documentRevision: () => 1,
            prefetchNewBlocks: async () => undefined,
            captureForCopy,
        })).toBe(true);

        const [source, copy] = blocks(editor);
        expect(source).toMatchObject({ blockUid: 'source', matrixAnchorUid: 'anchor-1', fieldSlots: [] });
        expect(copy.blockUid).not.toBe('source');
        expect(copy.matrixAnchorUid).toBeNull();
        expectIndependentRows(copy.fieldSlots.rows);
        const body = (Object.values(copy.fieldSlots.rows.entries) as Array<Record<string, any>>)[0].fields.body;
        expect(JSON.parse(body).attrs).toEqual({ schemaVersion: 2 });
    });

    it.each([
        ['matrixFieldsNotLoaded'],
        ['matrixHiddenField'],
        ['matrixNestedContent'],
    ] as const)('refuses a Duplicate it can’t copy, with a notice (%s)', async (code) => {
        const { editor, manifest, captureForCopy, rejected } = createHarness(refuse(code));
        const before = editor.getJSON();
        expect(await duplicateBlock(editor, 'source', {
            manifest,
            documentRevision: () => 1,
            prefetchNewBlocks: async () => undefined,
            captureForCopy,
        })).toBe(false);
        expect(editor.getJSON()).toEqual(before);
        expect(rejected).toEqual([{ code, operation: 'duplicate' }]);
    });

    it.each(['copy', 'cut'] as const)('puts untouched Matrix rows on the clipboard for a %s and pastes them as new rows', (operation) => {
        const { editor } = createHarness(readWidget(rowBodyInput()));
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const { event, data } = clipboardEvent(operation);
        editor.view.dom.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);

        const payload = JSON.parse(data.get(OPAQUE_CLIPBOARD_MIME)!);
        const rows = payload.content[0].attrs.fieldSlots.rows;
        expect(rows.entries['uid:row-a'].fields.text).toBe('Row A');
        expect(JSON.parse(rows.entries['uid:row-a'].fields.body).attrs).toEqual({ schemaVersion: 2 });
        expect(blocks(editor)).toHaveLength(operation === 'cut' ? 0 : 1);

        editor.commands.focus('end');
        editor.view.dom.dispatchEvent(clipboardEvent('paste', data).event);
        const pasted = blocks(editor).at(-1)!;
        expect(pasted.blockUid).not.toBe('source');
        expect(pasted.matrixAnchorUid).toBeNull();
        expectIndependentRows(pasted.fieldSlots.rows);
    });

    it('renders pasted Blocks’ fields before inserting them', async () => {
        let release!: () => void;
        const prefetched: string[] = [];
        const { editor } = createHarness(readWidget(), undefined, async (slice) => {
            prefetched.push(...((slice as { content: CanonicalNode[] }).content
                .map((node) => String(node.attrs?.blockUid))));
            await new Promise<void>((resolve) => { release = resolve; });
        });
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const { data } = clipboardEvent('copy');
        editor.view.dom.dispatchEvent(clipboardEvent('copy', data).event);
        editor.commands.focus('end');
        editor.view.dom.dispatchEvent(clipboardEvent('paste', data).event);

        // The pasted Block waits for its fields, so no save can include it first.
        await Promise.resolve();
        expect(blocks(editor)).toHaveLength(1);
        expect(prefetched).toHaveLength(1);
        expect(prefetched[0]).not.toBe('source');
        release();
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(blocks(editor).map((block) => block.blockUid)).toEqual(['source', prefetched[0]]);
        expectIndependentRows(blocks(editor)[1].fieldSlots.rows);
    });

    it('copies without changing the source document or its undo history', () => {
        const { editor } = createHarness(readWidget());
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const before = editor.getJSON();
        const depth = undoDepth(editor.state);
        editor.view.dom.dispatchEvent(clipboardEvent('copy').event);
        expect(editor.getJSON()).toEqual(before);
        expect(undoDepth(editor.state)).toBe(depth);
    });

    it('copies the flushed rows when the author edited them before copying', () => {
        const edited = { entries: { 'row-a': { type: 'row', fields: { text: 'Edited A' } } }, sortOrder: ['row-a'] };
        const reads: boolean[] = [];
        const widget = readWidget();
        const { editor } = createHarness((blockUid, placementUid, context) => {
            reads.push(context.flushed);
            return widget(blockUid, placementUid, context);
        }, (target) => {
            // What #flushMountedFields does with an edited row.
            const pos = findBlockPosition(target, 'source')!;
            target.view.dispatch(target.state.tr.setMeta('addToHistory', false)
                .setNodeAttribute(pos, 'fieldSlots', { rows: edited }));
        });
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const { event, data } = clipboardEvent('copy');
        editor.view.dom.dispatchEvent(event);

        const rows = JSON.parse(data.get(OPAQUE_CLIPBOARD_MIME)!).content[0].attrs.fieldSlots.rows;
        expect(rows).toEqual(edited);
        expect(reads).toEqual([true]);
    });

    it.each(['copy', 'cut'] as const)('refuses a %s it can’t copy, leaving the clipboard and source alone', (operation) => {
        const { editor, rejected } = createHarness(refuse('matrixFieldsNotLoaded'));
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const { event, data } = clipboardEvent(operation);
        editor.view.dom.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(rejected).toEqual([{ code: 'matrixFieldsNotLoaded', operation }]);
        expect(data.size).toBe(0);
        expect(blocks(editor)).toHaveLength(1);
    });
});

/** A stand-in for VizyEditorElement: its host registry, and the nested editors in its wrappers. */
interface FakeEditor { hosts: FieldHostRegistry }

function mountedHost(editor: FakeEditor, blockUid: string, fields: Array<{ uid: string; wrapper?: HTMLElement; hasRows?: boolean; editable?: boolean }>) {
    const record = editor.hosts.acquire(blockUid, 'cards', 'layout', 'hash');
    record.status = 'mounted';
    record.response = { fields: fields.map((field) => ({
        fieldLayoutElementUid: field.uid,
        fieldUid: field.uid,
        fieldHandle: field.uid,
        fieldType: 'craft\\fields\\Matrix',
        adapterId: 'craft.matrix',
        wrapperId: `${blockUid}-${field.uid}-field`,
        ...(field.hasRows === undefined ? {} : { matrixHasRows: field.hasRows }),
        ...(field.editable === undefined ? {} : { matrixEditable: field.editable }),
    })) } as any;
    for (const field of fields) {
        if (!field.wrapper) continue;
        field.wrapper.id = `${blockUid}-${field.uid}-field`;
        record.root.append(field.wrapper);
    }
    return record;
}

function hostAccess(nested: Map<Element, FakeEditor>): CopyHostAccess<FakeEditor> {
    return {
        record: (editor, uid) => editor.hosts.get(uid),
        wrapper: (_editor, record, id) => record.root.querySelector<HTMLElement>(`#${CSS.escape(id)}`),
        nestedEditor: (wrapper) => {
            const element = wrapper.querySelector('[data-fake-editor]');
            return element ? nested.get(element) ?? null : null;
        },
    };
}

describe('reading a Block’s Matrix rows from its editor', () => {
    it('reads a mounted widget, and refuses fields that are still loading or failed', () => {
        const editor = { hosts: new FieldHostRegistry() };
        mountedHost(editor, 'source', [{ uid: 'rows', wrapper: matrixWidget() }]);
        const access = hostAccess(new Map());
        expect(readMatrixForCopy(editor, access, 'source', 'rows', [], false)).toMatchObject({ sortOrder: ['row-a', 'row-b'] });
        // A flushed value is only checked.
        expect(readMatrixForCopy(editor, access, 'source', 'rows', [], true)).toBeUndefined();

        editor.hosts.get('source')!.status = 'loading';
        expect(() => readMatrixForCopy(editor, access, 'source', 'rows', [], false))
            .toThrow(expect.objectContaining({ code: 'matrixFieldsNotLoaded' }));
        expect(() => readMatrixForCopy(editor, access, 'missing', 'rows', [], false))
            .toThrow(expect.objectContaining({ code: 'matrixFieldsNotLoaded' }));
        // With a flushed value, an unreadable widget isn't a reason to refuse.
        expect(readMatrixForCopy(editor, access, 'source', 'rows', [], true)).toBeUndefined();
    });

    it('skips a hidden Matrix field only when the server said it has no rows', () => {
        const editor = { hosts: new FieldHostRegistry() };
        mountedHost(editor, 'empty', [{ uid: 'rows', hasRows: false }]);
        mountedHost(editor, 'filled', [{ uid: 'rows', hasRows: true }]);
        mountedHost(editor, 'unknown', [{ uid: 'rows' }]);
        const access = hostAccess(new Map());
        expect(readMatrixForCopy(editor, access, 'empty', 'rows', [], false)).toBeUndefined();
        for (const uid of ['filled', 'unknown']) {
            expect(() => readMatrixForCopy(editor, access, uid, 'rows', [], false))
                .toThrow(expect.objectContaining({ code: 'matrixHiddenField' }));
        }
    });

    it('refuses a Matrix field the author can’t edit when it has rows', () => {
        // Craft renders it static, so its rows have no inputs to read.
        const staticWidget = () => {
            const root = document.createElement('div');
            root.className = 'field';
            root.dataset.type = 'craft\\fields\\Matrix';
            root.innerHTML = '<div class="matrixblock static" data-id="11"><div>Row A</div></div>';
            return root;
        };
        const editor = { hosts: new FieldHostRegistry() };
        mountedHost(editor, 'locked', [{ uid: 'rows', wrapper: staticWidget(), hasRows: true, editable: false }]);
        mountedHost(editor, 'locked-empty', [{ uid: 'rows', wrapper: staticWidget(), hasRows: false, editable: false }]);
        mountedHost(editor, 'editable', [{ uid: 'rows', wrapper: matrixWidget(), hasRows: true, editable: true }]);
        const access = hostAccess(new Map());

        expect(() => readMatrixForCopy(editor, access, 'locked', 'rows', [], false))
            .toThrow(expect.objectContaining({ code: 'matrixReadOnlyField' }));
        expect(readMatrixForCopy(editor, access, 'locked-empty', 'rows', [], false)).toBeNull();
        expect(readMatrixForCopy(editor, access, 'editable', 'rows', [], false)).toMatchObject({ sortOrder: ['row-a', 'row-b'] });
    });

    it('refuses a Duplicate and a cut of a Block with a Matrix field the author can’t edit', async () => {
        const { editor, manifest, captureForCopy, rejected } = createHarness(refuse('matrixReadOnlyField'));
        expect(await duplicateBlock(editor, 'source', {
            manifest,
            documentRevision: () => 1,
            prefetchNewBlocks: async () => undefined,
            captureForCopy,
        })).toBe(false);
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const { event, data } = clipboardEvent('cut');
        editor.view.dom.dispatchEvent(event);

        expect(rejected).toEqual([
            { code: 'matrixReadOnlyField', operation: 'duplicate' },
            { code: 'matrixReadOnlyField', operation: 'cut' },
        ]);
        expect(data.size).toBe(0);
        expect(blocks(editor)).toHaveLength(1);
    });

    it('follows hosted placements to the nested editor, and refuses a hidden one', () => {
        const outer = { hosts: new FieldHostRegistry() };
        const inner = { hosts: new FieldHostRegistry() };
        const hostedWrapper = document.createElement('div');
        const innerElement = document.createElement('div');
        innerElement.dataset.fakeEditor = '';
        hostedWrapper.append(innerElement);
        mountedHost(outer, 'host', [{ uid: 'body', wrapper: hostedWrapper }]);
        mountedHost(outer, 'host-hidden', [{ uid: 'body' }]);
        mountedHost(inner, 'child', [{ uid: 'rows', wrapper: matrixWidget() }]);
        const access = hostAccess(new Map([[innerElement, inner]]));

        expect(readMatrixForCopy(outer, access, 'child', 'rows', [{ blockUid: 'host', placementUid: 'body' }], false))
            .toMatchObject({ sortOrder: ['row-a', 'row-b'] });
        // The Block is looked up only in the hosted field's own editor.
        expect(() => readMatrixForCopy(outer, access, 'child', 'rows', [], false))
            .toThrow(expect.objectContaining({ code: 'matrixFieldsNotLoaded' }));
        expect(() => readMatrixForCopy(outer, access, 'child', 'rows', [{ blockUid: 'host-hidden', placementUid: 'body' }], false))
            .toThrow(expect.objectContaining({ code: 'matrixHiddenHostedField' }));
    });
});

describe('pasting while the pasted Blocks’ fields render', () => {
    it('pastes where the author pasted, after edits made while it waited', async () => {
        let release!: () => void;
        const { editor } = createHarness(readWidget(), undefined, async () => {
            await new Promise<void>((resolve) => { release = resolve; });
        });
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        const { data } = clipboardEvent('copy');
        editor.view.dom.dispatchEvent(clipboardEvent('copy', data).event);
        // Paste at the end of "Outro".
        editor.commands.focus('end');
        editor.view.dom.dispatchEvent(clipboardEvent('paste', data).event);

        // While the render is in flight, the author types before "Outro" and then
        // selects the original Block.
        const outroStart = editor.state.doc.child(0).nodeSize + 1;
        editor.commands.insertContentAt(outroStart, 'Typed ');
        editor.commands.setNodeSelection(findBlockPosition(editor, 'source')!);
        release();
        await new Promise((resolve) => setTimeout(resolve, 0));

        const content = editor.getJSON().content!;
        expect(content.map((node) => node.type)).toEqual(['vizyBlock', 'paragraph', 'vizyBlock']);
        expect(content[0].attrs?.blockUid).toBe('source');
        expect((content[1].content?.[0] as { text?: string } | undefined)?.text).toBe('Typed Outro');
        expect(content[2].attrs?.blockUid).not.toBe('source');
    });

    it('clears an earlier refusal notice when a later Duplicate succeeds', async () => {
        const { editor, manifest, captureForCopy } = createHarness(readWidget());
        const cleared: string[] = [];
        editor.view.dom.addEventListener('vizy-block-duplicated', () => cleared.push('duplicated'));
        expect(await duplicateBlock(editor, 'source', {
            manifest,
            documentRevision: () => 1,
            prefetchNewBlocks: async () => undefined,
            captureForCopy,
        })).toBe(true);
        expect(cleared).toEqual(['duplicated']);
    });
});
