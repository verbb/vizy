import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    installVizyMatrixPaste,
    type CopiedElement,
    type MatrixInputLike,
} from '../../src/web/assets/field/src/ts/craft-matrix-paste';

const original = vi.fn(async () => undefined);
const requests: Array<{ action: string; data: Record<string, unknown> }> = [];
const log: string[] = [];
let copied: CopiedElement[] = [];
let failRequest = false;

function wrap(name: string) {
    const item = {
        name,
        jquery: '3.7.1',
        length: 1,
        addClass: (value: string) => { log.push(`${name}.addClass:${value}`); return item; },
        removeClass: (value: string) => { log.push(`${name}.removeClass:${value}`); return item; },
        insertBefore: (target: { name: string }) => { log.push(`${name}.insertBefore:${target.name}`); return item; },
        appendTo: (target: { name: string }) => { log.push(`${name}.appendTo:${target.name}`); return item; },
        children: () => item,
    };
    return item;
}

function input(
    namespace: string,
    ownerElementType = 'verbb\\vizy\\elements\\Block',
    canPaste = (info: CopiedElement[]) => info.length > 0,
): MatrixInputLike & { pasteEntries($before?: unknown): Promise<void> } {
    return Object.assign(Object.create((window.Craft as any).MatrixInput.prototype), {
        settings: { fieldId: 7, ownerId: 31, ownerElementType, siteId: 1, namespace },
        elementEditor: { pause: () => { log.push('pause'); }, resume: () => { log.push('resume'); } },
        $entriesContainer: wrap('entries'),
        $pasteBtn: wrap('pasteBtn'),
        entrySelect: { addItems: () => log.push('select') },
        canPaste,
        trigger: (event: string) => log.push(`trigger:${event}`),
        updateAddEntryBtn: () => log.push('updateAddEntryBtn'),
    });
}

beforeEach(() => {
    original.mockClear();
    requests.length = 0;
    log.length = 0;
    failRequest = false;
    copied = [
        { type: 'craft\\elements\\Entry', id: 101, data: { entryTypeId: 3 } },
        { type: 'craft\\elements\\Entry', id: 102, data: { entryTypeId: 3 } },
    ];
    (window as any).$ = (html: string) => wrap(html);
    (window as any).Craft = {
        MatrixInput: Object.assign(function MatrixInput() {}, {
            prototype: { pasteEntries: original },
            Entry: function Entry() { log.push('entry'); },
        }),
        cp: {
            getCopiedElements: () => copied,
            displayError: (message?: string) => log.push(`error:${message}`),
            announce: () => undefined,
        },
        sendActionRequest: async (_method: string, action: string, config: { data: Record<string, unknown> }) => {
            requests.push({ action, data: config.data });
            if (failRequest) throw { response: { data: { message: 'Invalid source element ID: 102' } } };
            return { data: { blockHtml: `row-${config.data.duplicate}`, headHtml: '', bodyHtml: '' } };
        },
        appendHeadHtml: async () => undefined,
        appendBodyHtml: async () => undefined,
        initUiElements: () => undefined,
    };
    installVizyMatrixPaste();
});

afterEach(() => {
    delete (window as any).Craft;
    delete (window as any).$;
});

describe('Matrix Paste inside Vizy Blocks', () => {
    it('renders pasted entries through Vizy’s create-entry path instead of duplicating them onto the owner', async () => {
        const target = input('vizyHost[signed][block][fields][fields][rows]');
        await target.pasteEntries(wrap('rowB'));

        expect(original).not.toHaveBeenCalled();
        expect(requests.map((request) => request.action)).toEqual(['matrix/create-entry', 'matrix/create-entry']);
        expect(requests[0].data).toEqual({
            fieldId: 7,
            entryTypeId: 3,
            ownerId: 31,
            ownerElementType: 'verbb\\vizy\\elements\\Block',
            siteId: 1,
            namespace: 'vizyHost[signed][block][fields][fields][rows]',
            staticEntries: false,
            duplicate: 101,
        });
        expect(requests[1].data.duplicate).toBe(102);
        expect(log).toEqual([
            'pasteBtn.addClass:loading',
            'pause',
            'row-101.insertBefore:rowB', 'entry', 'trigger:entryAdded', 'select',
            'row-102.insertBefore:rowB', 'entry', 'trigger:entryAdded', 'select',
            'updateAddEntryBtn',
            'pasteBtn.removeClass:loading',
            'resume',
        ]);
    });

    it('leaves other Matrix inputs to Craft’s own Paste', async () => {
        const target = input('fields[rows]');
        await target.pasteEntries(null);
        expect(original).toHaveBeenCalledOnce();
        expect(requests).toEqual([]);
    });

    it('inserts nothing when a copied entry is refused', async () => {
        failRequest = true;
        await input('vizyHost[signed][block][fields][fields][rows]').pasteEntries(null);
        expect(log).toEqual([
            'pasteBtn.addClass:loading',
            'error:Invalid source element ID: 102',
            'pasteBtn.removeClass:loading',
        ]);
    });

    it('leaves a native Matrix field nested in a Block’s rows to Craft’s own Paste', async () => {
        // Its namespace is under the Block's placement, but its owner is the row entry.
        await input('vizyHost[signed][block][fields][fields][rows][entries][uid:row][fields][inner]', 'craft\\elements\\Entry')
            .pasteEntries(null);
        expect(original).toHaveBeenCalledOnce();
        expect(requests).toEqual([]);
    });

    it('treats Craft 5.9 and 5.10’s click event as no insertion point', async () => {
        const event = { type: 'activate', target: document.createElement('button') };
        await input('vizyHost[signed][block][fields][fields][rows]').pasteEntries(event);
        expect(log).toContain('row-101.appendTo:entries');
        expect(log).toContain('row-102.appendTo:entries');
        // An empty jQuery collection isn't one either.
        log.length = 0;
        await input('vizyHost[signed][block][fields][fields][rows]').pasteEntries({ jquery: '3.7.1', length: 0 });
        expect(log).toContain('row-101.appendTo:entries');
    });

    it('pastes nothing when Craft says the copied entries don’t fit', async () => {
        await input('vizyHost[signed][block][fields][fields][rows]', undefined, () => false).pasteEntries(null);
        expect(requests).toEqual([]);
        expect(log).toEqual([]);
    });

    it('installs once', () => {
        const patched = (window.Craft as any).MatrixInput.prototype.pasteEntries;
        installVizyMatrixPaste();
        expect((window.Craft as any).MatrixInput.prototype.pasteEntries).toBe(patched);
    });
});

describe('installing Vizy’s Paste', () => {
    it('installs when a Matrix field first appears through a condition refresh', async () => {
        const { FieldLayoutLoader } = await import('../../src/web/assets/field/src/ts/FieldLayoutLoader');
        const { FieldHostRegistry } = await import('../../src/web/assets/field/src/ts/registries');
        // No Matrix input script yet, as when a Block's Matrix field starts hidden.
        const prototype = { pasteEntries: original } as Record<string, unknown>;
        (window as any).Craft = {
            sendActionRequest: async (_method: string, _action: string, config: { data: any }) => {
                // The refresh brings in Craft's Matrix input script with its head assets.
                (window as any).Craft.MatrixInput = Object.assign(function MatrixInput() {}, { prototype, Entry: function Entry() {} });
                return { data: {
                    ...config.data,
                    blockUid: 'block', blockTypeUid: 'type', fieldLayoutUid: 'layout', fieldLayoutHash: 'hash',
                    hostNamespace: 'vizyHost[block]', html: '', headHtml: '', bodyHtml: '', fields: [],
                    tabLabels: ['Content'], visibleElements: { tab: ['matrix'] }, staticElements: {}, refreshable: true,
                    missingElements: [{ uid: 'tab', id: 'vizyHost-block-content', elements: [
                        { uid: 'matrix', html: '<div data-layout-element="matrix"></div>', static: false },
                    ] }],
                } };
            },
            initUiElements() {},
        };
        const hosts = new FieldHostRegistry();
        const record = hosts.acquire('block', 'type', 'layout', 'hash');
        document.body.append(record.root);
        const block = { type: 'vizyBlock', attrs: { blockUid: 'block', blockTypeUid: 'type', enabled: true, fieldSlots: {} } };
        const loader = new FieldLayoutLoader(
            hosts,
            {
                manifestVersion: 1, uid: 'request', revision: '1', hash: 'h', registryRevision: 'r', schemaRevision: 's',
                enabledNodes: [], enabledMarks: [], internalNodes: ['doc', 'text', 'vizyBlock'], modules: [],
                field: { fieldUid: 'field', rootContentType: 'rich', blockTypePickerGroups: [], allowedBlockTypeUids: ['type'], insertableBlockTypeUids: ['type'], minBlocks: null, maxBlocks: null },
                blockTypes: { type: { uid: 'type', name: 'Type', handle: 'type', fieldLayoutUid: 'layout', fieldLayoutHash: 'hash' } },
                insertionItems: [],
            } as any,
            'token',
            () => ({ node: { type: { name: 'vizyBlock' }, attrs: block.attrs, toJSON: () => block } as any, revision: 2, destination: { kind: 'root' } }),
            () => undefined,
        );
        loader.adoptInitial({
            requestId: '', documentRevision: 0, blockHash: 'trusted', blockUid: 'block', blockTypeUid: 'type',
            fieldLayoutUid: 'layout', fieldLayoutHash: 'hash', hostNamespace: 'vizyHost[block]',
            html: '<div class="flex-fields" data-layout-tab="tab"><div class="hidden" data-layout-element="matrix" data-layout-element-placeholder></div></div>',
            headHtml: '', bodyHtml: '', fields: [], tabLabels: ['Content'], visibleElements: {}, staticElements: {}, refreshable: true,
        } as any);
        expect(prototype.__vizyPaste).toBeUndefined();

        loader.scheduleRefresh('block');
        await vi.waitFor(() => expect(prototype.__vizyPaste).toBe(true), { timeout: 1000 });
        loader.destroy();
        record.root.remove();
    });
});
