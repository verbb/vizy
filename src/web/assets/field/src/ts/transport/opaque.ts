import { Extension, Node } from '@tiptap/core';
import { Slice, type ContentMatch, type Schema } from '@tiptap/pm/model';
import { Plugin, PluginKey, type SelectionBookmark } from '@tiptap/pm/state';
import type { EditorView } from '@tiptap/pm/view';
import { regenerateAuthoredUids, type IdentitySchema } from '../identity';
import { MatrixCopyError } from '../matrix-copy';
import { carryLegacyAttrs, stripLegacyCarriers } from '../semantic/legacy-attrs';
import { sanitizeSemanticNodes } from '../semantic/sanitize';
import type { CanonicalNode } from '../types';

export const TRANSPORT_VERSION = 1;
export const OPAQUE_CLIPBOARD_MIME = 'application/x-vizy-opaque-slice+json';
export const RESERVED_TYPES = new Set(['unsupportedNode', 'unsupportedInlineNode']);
/** Resource budgets for untrusted private clipboard payloads. */
export const DEFAULT_LIMITS = Object.freeze({
    maxDocumentBytes: 256_000,
    maxRawBytes: 64_000,
    maxNodes: 2_000,
    maxDepth: 32,
    // Hosted fields wrap each nested document in several JSON containers.
    maxObjectDepth: 128,
    // 500-Block documents are a locked workload; breadth is bounded above
    // that fixture while attrs/raw payload bytes retain tighter limits.
    maxObjectWidth: 1_024,
    maxPlaceholders: 256,
    maxPlacementAttempts: 2_048,
});
type Limits = { [Key in keyof typeof DEFAULT_LIMITS]: number };

// Clipboard budgets must not prevent existing documents from opening or being saved.
// Keep structural and opaque-placeholder safeguards, but do not impose arbitrary
// byte, node-count, or collection-width caps on normal document content.
const DOCUMENT_LIMITS: Limits = Object.freeze({
    ...DEFAULT_LIMITS,
    maxDocumentBytes: Infinity,
    maxRawBytes: Infinity,
    maxNodes: Infinity,
    maxPlaceholders: Infinity,
    maxPlacementAttempts: Infinity,
    maxObjectWidth: Infinity,
    // A Hosted envelope adds several JSON containers per editor level. Match
    // PHP's JSON depth boundary rather than the private clipboard's small budget.
    maxObjectDepth: 512,
});

export class TransportIntegrityError extends Error {
    constructor(readonly code: string, readonly path: string) {
        super(`${code} at ${path}`);
    }
}

const clone = <T>(value: T): T => structuredClone(value);
const bytes = (value: unknown): number => new TextEncoder().encode(JSON.stringify(value)).length;
const record = (value: unknown): value is Record<string, unknown> => value !== null && typeof value === 'object' && !Array.isArray(value);

function assertJson(value: unknown, path: string, limits: Limits, depth = 0): void {
    if (depth > limits.maxObjectDepth) throw new TransportIntegrityError('objectDepthExceeded', path);
    if (Array.isArray(value)) {
        if (value.length > limits.maxObjectWidth) throw new TransportIntegrityError('objectWidthExceeded', path);
        value.forEach((item, index) => assertJson(item, `${path}[${index}]`, limits, depth + 1));
    } else if (record(value)) {
        if (Object.keys(value).length > limits.maxObjectWidth) throw new TransportIntegrityError('objectWidthExceeded', path);
        Object.entries(value).forEach(([key, item]) => assertJson(item, `${path}.${key}`, limits, depth + 1));
    } else if (value !== null && !['string', 'number', 'boolean'].includes(typeof value)) {
        throw new TransportIntegrityError('nonJsonValue', path);
    } else if (typeof value === 'number' && !Number.isFinite(value)) {
        throw new TransportIntegrityError('nonJsonValue', path);
    }
}

function validateNode(
    value: unknown,
    path: string,
    limits: Limits,
    state: { nodes: number },
    depth = 0,
    allowReserved = false,
): asserts value is CanonicalNode {
    if (!record(value) || typeof value.type !== 'string' || !value.type) throw new TransportIntegrityError('invalidNode', path);
    if (!allowReserved && RESERVED_TYPES.has(value.type)) throw new TransportIntegrityError('reservedCanonicalType', path);
    if (++state.nodes > limits.maxNodes) throw new TransportIntegrityError('nodeCountExceeded', path);
    if (depth > limits.maxDepth) throw new TransportIntegrityError('nodeDepthExceeded', path);
    if ('attrs' in value && !record(value.attrs)) throw new TransportIntegrityError('invalidNodeAttrs', `${path}.attrs`);
    if ('marks' in value) {
        if (!Array.isArray(value.marks)) throw new TransportIntegrityError('invalidMarks', `${path}.marks`);
        value.marks.forEach((mark, index) => {
            const markPath = `${path}.marks[${index}]`;
            if (!record(mark) || typeof mark.type !== 'string' || !mark.type) {
                throw new TransportIntegrityError('invalidMark', markPath);
            }
            if ('attrs' in mark && !record(mark.attrs)) {
                throw new TransportIntegrityError('invalidMarkAttrs', `${markPath}.attrs`);
            }
        });
    }
    if (value.type === 'text' && (typeof value.text !== 'string' || !value.text)) throw new TransportIntegrityError('missingText', path);
    if (value.type !== 'text' && 'text' in value) throw new TransportIntegrityError('nonTextNodeText', path);
    if ('content' in value) {
        if (!Array.isArray(value.content)) throw new TransportIntegrityError('invalidContent', `${path}.content`);
        value.content.forEach((child, index) => validateNode(child, `${path}.content[${index}]`, limits, state, depth + 1, allowReserved));
    }
}

function validateDocument(value: unknown, limits: Limits, allowReserved: boolean): asserts value is CanonicalNode {
    if (Number.isFinite(limits.maxDocumentBytes) && bytes(value) > limits.maxDocumentBytes) {
        throw new TransportIntegrityError('documentBytesExceeded', '$');
    }
    // Validate JSON once, rather than rescanning every descendant at each node.
    assertJson(value, '$', limits);
    validateNode(value, '$', limits, { nodes: 0 }, 0, allowReserved);
    if (value.type !== 'doc') throw new TransportIntegrityError('invalidDocumentRoot', '$');
}

type OpaqueRequest = { opaque: true; rawNode: CanonicalNode; reason: 'unknownNode' | 'unknownMark' };
const request = (rawNode: CanonicalNode, reason: OpaqueRequest['reason']): OpaqueRequest => ({ opaque: true, rawNode: clone(rawNode), reason });
const isRequest = (value: CanonicalNode | OpaqueRequest): value is OpaqueRequest => 'opaque' in value;
const placeholder = (type: string, item: OpaqueRequest): CanonicalNode => ({
    type,
    attrs: {
        transportVersion: TRANSPORT_VERSION,
        reason: item.reason,
        originalType: item.rawNode.type,
        rawNode: clone(item.rawNode) as never,
    },
});
const accepts = (schema: Schema, value: CanonicalNode): boolean => {
    try {
        schema.nodeFromJSON(value).check();
        return true;
    } catch {
        return false;
    }
};

function place(schema: Schema, parent: CanonicalNode, children: Array<CanonicalNode | OpaqueRequest>, limits: Limits): CanonicalNode[] | null {
    const parentType = schema.nodes[parent.type];
    if (!parentType) return null;

    // Follow ProseMirror's content-expression automaton instead of trying every
    // inline/block placeholder permutation. The automaton deduplicates equal
    // states, keeping this linear for ordinary schemas even with hundreds of
    // unknown siblings.
    let states = new Map<ContentMatch, CanonicalNode[]>([[parentType.contentMatch, []]]);
    let attempts = 0;

    for (const child of children) {
        const candidates = isRequest(child)
            ? ['unsupportedInlineNode', 'unsupportedNode'].map((type) => placeholder(type, child))
            : [child];
        const nextStates = new Map<ContentMatch, CanonicalNode[]>();
        for (const [match, placed] of states) {
            for (const candidate of candidates) {
                if (++attempts > limits.maxPlacementAttempts) {
                    throw new TransportIntegrityError('placementAttemptsExceeded', '$');
                }
                const candidateType = schema.nodes[candidate.type];
                const next = candidateType ? match.matchType(candidateType) : null;
                if (!next || nextStates.has(next) || !accepts(schema, candidate)) continue;
                nextStates.set(next, [...placed, candidate]);
            }
        }
        if (!nextStates.size) return null;
        states = nextStates;
    }

    for (const [match, placed] of states) {
        if (match.validEnd && accepts(schema, { ...parent, content: placed })) return placed;
    }
    return null;
}

export function adaptCanonicalForEditor(
    input: CanonicalNode,
    schema: Schema,
    manifest: { nodes: string[]; marks: string[] },
    overrides: Partial<Limits> = {},
): CanonicalNode {
    const limits = { ...DOCUMENT_LIMITS, ...overrides };
    validateDocument(input, limits, false);
    const nodes = new Set(manifest.nodes);
    const marks = new Set(manifest.marks);
    if ([...RESERVED_TYPES].some((type) => nodes.has(type))) throw new TransportIntegrityError('reservedManifestType', '$');
    let placeholders = 0;

    const walk = (node: CanonicalNode): CanonicalNode | OpaqueRequest => {
        if (!nodes.has(node.type)) return request(node, 'unknownNode');
        if (node.marks?.some((mark) => !marks.has(mark.type))) return request(node, 'unknownMark');
        if (!node.content) return clone(node);
        const children = node.content.map(walk);
        const placed = place(schema, node, children, limits);
        if (!placed) return request(node, children.find(isRequest)?.reason ?? 'unknownNode');
        placeholders += children.filter(isRequest).length;
        if (placeholders > limits.maxPlaceholders) throw new TransportIntegrityError('placeholderCountExceeded', '$');
        const { content: _content, ...own } = node;
        return { ...clone(own), content: placed };
    };
    const output = walk(input);
    if (isRequest(output)) throw new TransportIntegrityError('noSafePlaceholderPlacement', '$');
    // Placeholders keep their raw node in attrs, and their types don't declare legacy attributes.
    carryLegacyAttrs(output, schema);
    if (!accepts(schema, output)) throw new TransportIntegrityError('transportSchemaMismatch', '$');
    return output;
}

function restorePlaceholder(node: CanonicalNode, path: string, limits: Limits): CanonicalNode {
    if (Object.keys(node).sort().join(',') !== 'attrs,type' || !record(node.attrs)) {
        throw new TransportIntegrityError('invalidPlaceholderShape', path);
    }
    const attrs = node.attrs as Record<string, unknown>;
    if (Object.keys(attrs).sort().join(',') !== 'originalType,rawNode,reason,transportVersion') {
        throw new TransportIntegrityError('invalidPlaceholderAttrs', `${path}.attrs`);
    }
    if (attrs.transportVersion !== TRANSPORT_VERSION) throw new TransportIntegrityError('unsupportedTransportVersion', path);
    if (!['unknownNode', 'unknownMark'].includes(String(attrs.reason))) throw new TransportIntegrityError('invalidPlaceholderReason', path);
    if (!record(attrs.rawNode) || attrs.originalType !== attrs.rawNode.type) throw new TransportIntegrityError('placeholderTypeMismatch', path);
    if (bytes(attrs.rawNode) > limits.maxRawBytes) throw new TransportIntegrityError('rawBytesExceeded', path);
    assertJson(attrs.rawNode, `${path}.attrs.rawNode`, limits);
    validateNode(attrs.rawNode, `${path}.attrs.rawNode`, limits, { nodes: 0 });
    return clone(attrs.rawNode);
}

export function restoreCanonicalFromEditor(input: CanonicalNode, overrides: Partial<Limits> = {}): CanonicalNode {
    const limits = { ...DOCUMENT_LIMITS, ...overrides };
    validateDocument(input, limits, true);
    let count = 0;
    const walk = (node: CanonicalNode, path: string): CanonicalNode => {
        if (RESERVED_TYPES.has(node.type)) {
            if (++count > limits.maxPlaceholders) throw new TransportIntegrityError('placeholderCountExceeded', path);
            return restorePlaceholder(node, path, limits);
        }
        const { content, ...own } = node;
        const output = clone(own) as CanonicalNode;
        if (content) output.content = content.map((child, index) => walk(child, `${path}.content[${index}]`));
        return output;
    };
    const output = walk(input, '$');
    // ProseMirror omits empty `content` from toJSON(); an emptied editor therefore
    // yields `{type:'doc', attrs}` with no list. Canonical envelopes always carry one
    // so DocumentParser (and empty clears) round-trip cleanly.
    if (!('content' in output) || output.content === undefined) {
        output.content = [];
    }
    validateDocument(output, limits, false);
    try {
        // Sanitizing first, so it still sees the shape the editor produced, and dropping
        // empty attributes only on the way out.
        return dropNullAttrs(sanitizeSemanticNodes(output));
    } catch (error) {
        const code = error instanceof Error ? error.message.split(' ')[0] : 'semanticSanitizeFailed';
        throw new TransportIntegrityError(code, '$');
    }
}

/**
 * Drops attributes that are explicitly null on the way into storage.
 *
 * ProseMirror serialises every attribute a node's type declares, default included, so an
 * extension that adds one to a common node writes it into every document — loading
 * TextAlign for alignment buttons put `"textAlign": null` on every paragraph and heading
 * that had never been aligned. A null attribute says nothing that its absence does not:
 * the schema puts the default back on the way in.
 *
 * It also keeps the canonical parser's own rules satisfied. Several read a default with
 * `$attrs['siteMode'] ?? 'current'`, which an absent key satisfies and an explicit null
 * does not — a null there is rejected as an invalid value rather than read as unset.
 */
function dropNullAttrs(node: CanonicalNode): CanonicalNode {
    const output = node as CanonicalNode & { attrs?: Record<string, unknown>; marks?: CanonicalNode[] };

    if (record(output.attrs)) {
        const kept = Object.entries(output.attrs).filter(([, value]) => value !== null);
        if (kept.length !== Object.keys(output.attrs).length) {
            // An attrs object emptied entirely is dropped, since `{}` is not a shape the
            // editor would have produced for a node that has no attributes.
            if (kept.length === 0) delete output.attrs;
            else output.attrs = Object.fromEntries(kept);
        }
    }

    output.marks?.forEach((mark) => dropNullAttrs(mark));
    output.content?.forEach((child) => dropNullAttrs(child));

    return output;
}

export interface OpaqueSliceJson {
    content: CanonicalNode[];
    openStart: number;
    openEnd: number;
}

/**
 * Private clipboard data is still untrusted. Validate the complete slice and
 * every placeholder before ProseMirror is allowed to construct or insert it.
 */
export function validateOpaqueSlice(input: unknown, overrides: Partial<Limits> = {}): OpaqueSliceJson {
    const limits = { ...DEFAULT_LIMITS, ...overrides };
    if (!record(input) || Object.keys(input).some((key) => !['content', 'openStart', 'openEnd'].includes(key))) {
        throw new TransportIntegrityError('invalidSliceShape', '$clipboard');
    }
    if (
        !Array.isArray(input.content)
        || ('openStart' in input && !Number.isInteger(input.openStart))
        || ('openEnd' in input && !Number.isInteger(input.openEnd))
        || Number(input.openStart ?? 0) < 0
        || Number(input.openEnd ?? 0) < 0
    ) throw new TransportIntegrityError('invalidSliceShape', '$clipboard');
    if (bytes(input) > limits.maxDocumentBytes) {
        throw new TransportIntegrityError('documentBytesExceeded', '$clipboard');
    }

    const state = { nodes: 0 };
    let placeholders = 0;
    input.content.forEach((node, index) => {
        assertJson(node, `$clipboard.content[${index}]`, limits);
        validateNode(node, `$clipboard.content[${index}]`, limits, state, 0, true);
    });
    const inspect = (node: CanonicalNode, path: string): void => {
        const canonical = node as CanonicalNode;
        if (RESERVED_TYPES.has(canonical.type)) {
            if (++placeholders > limits.maxPlaceholders) {
                throw new TransportIntegrityError('placeholderCountExceeded', path);
            }
            restorePlaceholder(canonical, path, limits);
            return;
        }
        canonical.content?.forEach((child, index) => inspect(child, `${path}.content[${index}]`));
    };
    (input.content as CanonicalNode[]).forEach((node, index) => inspect(node, `$clipboard.content[${index}]`));
    return {
        ...clone(input),
        content: clone(input.content) as CanonicalNode[],
        openStart: Number(input.openStart ?? 0),
        openEnd: Number(input.openEnd ?? 0),
    };
}

function transportNode(name: string, inline: boolean) {
    const label = inline
        ? 'Unsupported formatting — preserved but not editable'
        : 'Unsupported content — preserved but not editable';
    return Node.create({
        name, inline, group: inline ? 'inline' : 'block', atom: true, selectable: true, draggable: !inline,
        addAttributes: () => ({
            transportVersion: { default: null, rendered: false },
            reason: { default: null, rendered: false },
            originalType: { default: null, rendered: false },
            rawNode: { default: null, rendered: false },
        }),
        parseHTML: () => [],
        renderHTML: () => [inline ? 'span' : 'div', {
            class: inline ? 'vizy-unsupported-inline' : 'vizy-unsupported-block',
            contenteditable: 'false',
            'aria-label': label,
        }, label],
    });
}

export const UnsupportedNode = transportNode('unsupportedNode', false);
export const UnsupportedInlineNode = transportNode('unsupportedInlineNode', true);

function privateSliceContent(slice: unknown): { containsPrivate: boolean; containsOpaque: boolean } {
    let containsPrivate = false;
    let containsOpaque = false;
    const walk = (value: unknown): void => {
        if (!value || typeof value !== 'object') return;
        const node = value as { type?: unknown; content?: unknown };
        if (typeof node.type === 'string') {
            if (RESERVED_TYPES.has(node.type)) {
                containsPrivate = true;
                containsOpaque = true;
            } else if (node.type === 'vizyBlock') {
                containsPrivate = true;
            }
        }
        if (Array.isArray(node.content)) node.content.forEach(walk);
    };
    if (typeof slice === 'object' && slice) {
        const content = (slice as { content?: unknown }).content;
        if (Array.isArray(content)) content.forEach(walk);
    }
    return { containsPrivate, containsOpaque };
}

/**
 * Whether a private clipboard payload holds Blocks or preserved nodes, which only the private
 * clipboard can paste. An unreadable payload counts too, so the private handler rejects it.
 */
export function carriesPrivateContent(encoded: string): boolean {
    try {
        return privateSliceContent(JSON.parse(encoded)).containsPrivate;
    } catch {
        return true;
    }
}

/**
 * Applies the field's Editor Config to a private paste as its HTML paste would: a heading at a
 * level the field doesn't allow becomes a paragraph, and marks the field doesn't have are dropped.
 * Nodes the field doesn't have make the slice unbuildable, which the paste handler deals with.
 * A link's `id` is dropped so a copy doesn't repeat it on the page. Anything the editor can't know,
 * such as which volumes or entries the field allows, is checked by the server on save.
 */
function conformPastedSlice(slice: OpaqueSliceJson, schema: Schema, headingLevels?: readonly number[]): OpaqueSliceJson {
    const conform = (node: CanonicalNode): CanonicalNode => {
        let next: CanonicalNode = { ...node };
        if (next.type === 'heading' && headingLevels?.length && !headingLevels.includes(Number(next.attrs?.level))) {
            const { level: _level, ...attrs } = next.attrs ?? {};
            next = { ...next, type: 'paragraph', attrs };
        }
        if (next.marks) {
            const marks = next.marks
                .filter((mark) => schema.marks[mark.type] !== undefined)
                .map((mark) => (mark.type === 'link' && mark.attrs?.id != null ? { ...mark, attrs: { ...mark.attrs, id: null } } : mark));
            if (marks.length) next.marks = marks;
            else delete next.marks;
        }
        if (next.content) next.content = next.content.map(conform);
        return next;
    };
    return { ...slice, content: slice.content.map(conform) };
}

const ELEMENT_LINK_TYPES = new Set(['entry', 'asset', 'category']);

/**
 * Whether a rich-text slice holds anything the editor's own HTML can't carry
 * back in: element links, new-window links and images. Their parse rules only
 * read ordinary HTML, so pasted HTML can't forge element links.
 */
function needsPrivateRichText(slice: unknown): boolean {
    const isLossyLink = (mark: unknown): boolean => {
        if (!mark || typeof mark !== 'object') return false;
        const { type, attrs } = mark as { type?: unknown; attrs?: Record<string, unknown> | null };
        return type === 'link' && (ELEMENT_LINK_TYPES.has(String(attrs?.type)) || attrs?.newWindow === true);
    };
    const walk = (value: unknown): boolean => {
        if (!value || typeof value !== 'object') return false;
        const node = value as { type?: unknown; marks?: unknown; content?: unknown };
        if (node.type === 'image') return true;
        if (Array.isArray(node.marks) && node.marks.some(isLossyLink)) return true;
        return Array.isArray(node.content) && node.content.some(walk);
    };
    const content = slice && typeof slice === 'object' ? (slice as { content?: unknown }).content : null;
    return Array.isArray(content) && content.some(walk);
}

function assertInsertableBlockTypes(slice: OpaqueSliceJson, insertable: ReadonlySet<string>): void {
    const walk = (node: CanonicalNode, path: string): void => {
        if (node.type === 'vizyBlock') {
            const uid = String((node.attrs as Record<string, unknown> | undefined)?.blockTypeUid ?? '');
            if (!insertable.has(uid)) {
                throw new TransportIntegrityError('blockTypeNotInsertable', path);
            }
        }
        node.content?.forEach((child, index) => walk(child, `${path}.content[${index}]`));
    };
    slice.content.forEach((node, index) => walk(node, `$clipboard.content[${index}]`));
}

/**
 * Where each paste that's waiting for its Blocks' fields will go. The positions
 * are mapped through every edit made while the render is in flight.
 */
type PendingPastes = ReadonlyMap<number, SelectionBookmark>;
const pendingPasteKey = new PluginKey<PendingPastes>('vizyPendingPastes');
let nextPendingPaste = 1;

export const OpaqueClipboard = Extension.create<{
    schemaIdentity: IdentitySchema;
    insertableBlockTypeUids: string[];
    /** The heading levels the field allows. All levels when not given. */
    headingLevels?: readonly number[];
    beforeCopy?: () => void;
    captureForCopy?: <T>(input: T) => T;
    /**
     * Renders pasted Blocks' fields before insertion and resolves to a discard for
     * a refused insert. Returns nothing when there's nothing to render.
     */
    prefetchPasted?: (slice: OpaqueSliceJson) => Promise<(() => void) | void> | undefined;
    /**
     * Reports a paste that's waiting for those fields. Resolves to false when it's
     * refused. `insertNow` stops waiting and pastes, as a failed render does.
     */
    pastePending?: (inserted: Promise<boolean>, insertNow: () => void) => void;
}>({
    name: 'opaqueClipboard',
    addOptions: () => ({ schemaIdentity: {}, insertableBlockTypeUids: [] }),
    addProseMirrorPlugins() {
        const schemaIdentity = this.options.schemaIdentity;
        const insertableBlockTypes = new Set(this.options.insertableBlockTypeUids);
        const beforeCopy = this.options.beforeCopy;
        const captureForCopy = this.options.captureForCopy;
        const prefetchPasted = this.options.prefetchPasted;
        const pastePending = this.options.pastePending;
        const headingLevels = this.options.headingLevels;
        /**
         * Rich text with element links, new-window links or images also goes on
         * the private clipboard, so a copy or cut pasted into a Vizy field keeps
         * them. Other apps still get the browser's usual text and HTML.
         */
        const copyRichText = (view: EditorView, event: ClipboardEvent, clipboard: DataTransfer, cut: boolean): boolean => {
            const content = view.state.selection.content();
            const slice = content.toJSON();
            if (!needsPrivateRichText(slice)) return false;
            const encoded = JSON.stringify(slice);
            try {
                // Too large for the private clipboard: use the HTML as before.
                validateOpaqueSlice(JSON.parse(encoded));
            } catch {
                return false;
            }
            const { dom, text } = view.serializeForClipboard(content);
            clipboard.setData('text/html', dom.innerHTML);
            clipboard.setData('text/plain', text);
            clipboard.setData(OPAQUE_CLIPBOARD_MIME, encoded);
            event.preventDefault();
            if (cut && view.editable) {
                view.dispatch(view.state.tr.deleteSelection().setMeta('uiEvent', 'cut').scrollIntoView());
            }
            return true;
        };
        const copySelection = (view: EditorView, event: ClipboardEvent, cut: boolean): boolean => {
            const clipboard = event.clipboardData;
            let slice = view.state.selection.content().toJSON();
            let inspection = privateSliceContent(slice);
            if (!clipboard) return false;
            if (!inspection.containsPrivate) return copyRichText(view, event, clipboard, cut);
            const rejectOpaqueClipboard = (): boolean => {
                event.preventDefault();
                view.dom.dispatchEvent(new CustomEvent('vizy-clipboard-rejected', {
                    bubbles: true,
                    detail: { code: 'opaqueClipboardUnsupported', operation: cut ? 'cut' : 'copy' },
                }));
                return true;
            };
            // Unknown nodes are grandfathered by occurrence, not generally
            // permitted by the destination schema. Copying or cutting one would
            // create a clipboard payload that cannot be inserted safely.
            if (inspection.containsOpaque) return rejectOpaqueClipboard();
            try {
                beforeCopy?.();
                slice = view.state.selection.content().toJSON();
                inspection = privateSliceContent(slice);
                if (!inspection.containsPrivate) return false;
                if (inspection.containsOpaque) return rejectOpaqueClipboard();
                // Saved Matrix rows aren't in a Block's attrs. Without them a
                // paste saves an empty Matrix, and a cut deletes the rows.
                if (captureForCopy) slice = captureForCopy(slice);
                const encoded = JSON.stringify(slice);
                // A cut must remain pasteable before its source is removed.
                if (cut) {
                    const slice = validateOpaqueSlice(JSON.parse(encoded));
                    assertInsertableBlockTypes(slice, insertableBlockTypes);
                }
            } catch (error) {
                // An unreadable live field must not silently copy its
                // older stored value through the native fallback.
                event.preventDefault();
                view.dom.dispatchEvent(new CustomEvent('vizy-clipboard-rejected', {
                    bubbles: true,
                    detail: {
                        code: error instanceof TransportIntegrityError || error instanceof MatrixCopyError
                            ? error.code
                            : 'fieldCaptureFailed',
                        operation: cut ? 'cut' : 'copy',
                    },
                }));
                return true;
            }
            const encoded = JSON.stringify(slice);
            const label = 'Vizy content';
            clipboard.setData(OPAQUE_CLIPBOARD_MIME, encoded);
            clipboard.setData('text/plain', label);
            clipboard.setData('text/html', `<span class="vizy-private-clipboard">${label}</span>`);
            event.preventDefault();
            if (cut && view.editable) {
                const before = view.state.doc;
                view.dispatch(view.state.tr.deleteSelection().setMeta('uiEvent', 'cut').scrollIntoView());
                if (view.state.doc.eq(before)) {
                    view.dom.dispatchEvent(new CustomEvent('vizy-clipboard-rejected', {
                        bubbles: true,
                        detail: { code: 'policyRejected', operation: 'cut' },
                    }));
                }
            }
            return true;
        };
        return [new Plugin<PendingPastes>({
            key: pendingPasteKey,
            state: {
                init: () => new Map(),
                apply(tr, pending) {
                    const change = tr.getMeta(pendingPasteKey) as { add?: [number, SelectionBookmark]; remove?: number } | undefined;
                    if (!change && (!tr.docChanged || !pending.size)) return pending;
                    const next = new Map<number, SelectionBookmark>();
                    for (const [id, bookmark] of pending) {
                        if (id !== change?.remove) next.set(id, tr.docChanged ? bookmark.map(tr.mapping) : bookmark);
                    }
                    if (change?.add) next.set(...change.add);
                    return next;
                },
            },
            props: {
                handleDOMEvents: {
                    copy: (view, event) => copySelection(view, event, false),
                    cut: (view, event) => copySelection(view, event, true),
                    paste(view, event) {
                        const encoded = event.clipboardData?.getData(OPAQUE_CLIPBOARD_MIME);
                        if (!encoded) return false;
                        const reject = (error: unknown): void => {
                            // A malformed private payload is consumed without mutation.
                            view.dom.dispatchEvent(new CustomEvent('vizy-clipboard-rejected', {
                                bubbles: true,
                                detail: {
                                    code: error instanceof TransportIntegrityError
                                        ? error.code
                                        : 'invalidPrivateSlice',
                                    operation: 'paste',
                                },
                            }));
                        };
                        let json: OpaqueSliceJson;
                        let richText = false;
                        try {
                            const parsed = JSON.parse(encoded);
                            const inspection = privateSliceContent(parsed);
                            richText = !inspection.containsPrivate;
                            if (inspection.containsOpaque) {
                                throw new TransportIntegrityError('opaqueClipboardUnsupported', '$clipboard');
                            }
                            // Only loading stored content may carry legacy attributes.
                            const validated = stripLegacyCarriers(validateOpaqueSlice(parsed));
                            assertInsertableBlockTypes(validated, insertableBlockTypes);
                            json = conformPastedSlice(regenerateAuthoredUids(validated, undefined, schemaIdentity), view.state.schema, headingLevels);
                            if (richText) Slice.fromJSON(view.state.schema, json);
                        } catch (error) {
                            // Rich text this field can't hold, such as an image in a field
                            // without images, pastes from its HTML copy as it always has.
                            if (richText && (event.clipboardData?.getData('text/html') || event.clipboardData?.getData('text/plain'))) {
                                return false;
                            }
                            event.preventDefault();
                            reject(error);
                            return true;
                        }
                        event.preventDefault();
                        const insert = (discard?: (() => void) | void, pendingId?: number): boolean => {
                            try {
                                const slice = Slice.fromJSON(view.state.schema, json);
                                const before = view.state.doc;
                                let tr = view.state.tr;
                                if (pendingId !== undefined) {
                                    // Paste where the author pasted, not where the selection is now.
                                    const bookmark = pendingPasteKey.getState(view.state)?.get(pendingId);
                                    tr = tr.setMeta(pendingPasteKey, { remove: pendingId });
                                    if (bookmark) tr = tr.setSelection(bookmark.resolve(tr.doc));
                                }
                                view.dispatch(tr.replaceSelection(slice).scrollIntoView());
                                if (view.state.doc.eq(before)) {
                                    throw new TransportIntegrityError('policyRejected', '$clipboard');
                                }
                                return true;
                            } catch (error) {
                                if (pendingId !== undefined && pendingPasteKey.getState(view.state)?.has(pendingId)) {
                                    view.dispatch(view.state.tr.setMeta(pendingPasteKey, { remove: pendingId }).setMeta('addToHistory', false));
                                }
                                discard?.();
                                reject(error);
                                return false;
                            }
                        };
                        // As Duplicate does, render the pasted Blocks' fields before they're
                        // inserted. Otherwise an autosave can save their copied Matrix rows
                        // before the row editors exist, leaving those editors with tokens for
                        // unsaved rows that every later save rejects.
                        let prefetching: Promise<(() => void) | void> | undefined;
                        try {
                            prefetching = prefetchPasted?.(json);
                        } catch {
                            // Still paste. open() renders the fields after insertion.
                            prefetching = undefined;
                        }
                        if (!prefetching) {
                            insert();
                            return true;
                        }
                        const pendingId = nextPendingPaste++;
                        view.dispatch(view.state.tr
                            .setMeta(pendingPasteKey, { add: [pendingId, view.state.selection.getBookmark()] })
                            .setMeta('addToHistory', false));
                        const rendered = prefetching.catch(() => undefined);
                        let insertNow!: () => void;
                        const stopWaiting = new Promise<void>((resolve) => {
                            insertNow = () => {
                                // The Block renders its own fields now, so drop these if they arrive.
                                void rendered.then((discard) => discard?.());
                                resolve();
                            };
                        });
                        const inserted = Promise.race([rendered, stopWaiting])
                            .then((discard) => {
                                if (view.isDestroyed) {
                                    discard?.();
                                    return true;
                                }
                                return insert(discard, pendingId);
                            });
                        pastePending?.(inserted, insertNow);
                        return true;
                    },
                },
            },
        })];
    },
});
