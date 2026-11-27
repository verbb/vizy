import { isHostedEnvelope, isMatrixCraft5Payload, type IdentitySchema } from './identity';
import type { FieldHostRecord } from './registries';
import { getFieldAdapter } from './transport/adapters';
import type { CanonicalNode, FieldMetadata, JsonValue } from './types';

export type MatrixCopyErrorCode =
    | 'matrixFieldsNotLoaded'
    | 'matrixHiddenField'
    | 'matrixHiddenHostedField'
    | 'matrixNestedContent'
    | 'matrixReadOnlyField';

/** Why a Block with Matrix rows can't be copied. The code picks the author's notice. */
export class MatrixCopyError extends Error {
    constructor(readonly code: MatrixCopyErrorCode) {
        super(code);
        this.name = 'MatrixCopyError';
    }
}

/** A hosted Vizy placement that contains the Block being read, outermost first. */
export interface HostedAncestor {
    blockUid: string;
    placementUid: string;
}

/**
 * Reads a Block's live Matrix value for a copy. `flushed` means the copy already
 * holds the value, so the read only checks the widget and returns undefined.
 * Throws a MatrixCopyError when the rows can't be copied safely.
 */
export type MatrixCopyReader = (
    blockUid: string,
    placementUid: string,
    context: { ancestors: readonly HostedAncestor[]; flushed: boolean },
) => unknown;

// Nested element fields keep their own rows, which a copied row can't carry.
const NESTED_ELEMENT_FIELD_TYPES = new Set([
    'craft\\fields\\Addresses',
    'craft\\fields\\Matrix',
    'benf\\neo\\Field',
    'verbb\\supertable\\fields\\SuperTableField',
]);

/**
 * Reads a Block's Matrix widget for a copy. A row with an Addresses, Matrix, Neo
 * or Super Table field that has items is refused. Cards and element indexes post
 * no values, and inline rows would be recreated with their source UIDs.
 */
export function readMatrixWidgetForCopy(wrapper: HTMLElement, adapterId: string): JsonValue {
    for (const field of wrapper.querySelectorAll<HTMLElement>('[data-type]')) {
        if (!NESTED_ELEMENT_FIELD_TYPES.has(field.dataset.type ?? '')) continue;
        if (field.querySelector('[data-id], [name*="[entries]["], [name*="[blocks]["]')) {
            throw new MatrixCopyError('matrixNestedContent');
        }
    }
    return getFieldAdapter(adapterId).read(wrapper);
}

/**
 * Makes a Matrix value safe to post as new rows. A row's Vizy field carries the
 * source row's storage token and editor ID, which a new row can't save with, so
 * they're removed. Rows whose Vizy content holds Matrix rows of its own, or that
 * hold a nested Matrix value, are refused because the copy can't take them along.
 */
export function prepareMatrixValueForCopy(value: unknown, schema: IdentitySchema): unknown {
    if (!isMatrixCraft5Payload(value)) return value;

    const entries: Record<string, unknown> = {};
    for (const [key, entry] of Object.entries(value.entries)) {
        if (!entry || typeof entry !== 'object' || Array.isArray(entry)) {
            entries[key] = entry;
            continue;
        }
        const row = entry as Record<string, unknown>;
        entries[key] = 'fields' in row ? { ...row, fields: prepareRowValue(row.fields, schema) } : row;
    }
    return { ...value, entries };
}

function prepareRowValue(value: unknown, schema: IdentitySchema): unknown {
    if (typeof value === 'string') {
        const document = parseHostedDocument(value);
        return document ? JSON.stringify(prepareRowDocument(document, schema)) : value;
    }
    if (isHostedEnvelope(value)) return prepareRowDocument(value, schema);
    if (isMatrixCraft5Payload(value) && Object.keys(value.entries).length) {
        throw new MatrixCopyError('matrixNestedContent');
    }
    if (Array.isArray(value)) return value.map((item) => prepareRowValue(item, schema));
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, prepareRowValue(item, schema)]));
    }
    return value;
}

function parseHostedDocument(value: string): CanonicalNode | null {
    if (!value.startsWith('{')) return null;
    try {
        const parsed = JSON.parse(value) as unknown;
        return isHostedEnvelope(parsed) ? parsed : null;
    } catch {
        return null;
    }
}

function prepareRowDocument(document: CanonicalNode, schema: IdentitySchema): CanonicalNode {
    const walk = (node: CanonicalNode): CanonicalNode => {
        const attrs = { ...((node.attrs as Record<string, unknown> | undefined) ?? {}) };
        if (node.type === 'doc') {
            delete attrs._storageToken;
            delete attrs._editorId;
        }
        if (node.type === 'vizyBlock') {
            if (typeof attrs.matrixAnchorUid === 'string' && attrs.matrixAnchorUid !== '') {
                throw new MatrixCopyError('matrixNestedContent');
            }
            const slots = attrs.fieldSlots;
            if (slots && typeof slots === 'object' && !Array.isArray(slots)) {
                const kinds = schema[String(attrs.blockTypeUid)]?.fieldSlotKinds ?? {};
                const next: Record<string, unknown> = {};
                for (const [placementUid, raw] of Object.entries(slots as Record<string, unknown>)) {
                    if (kinds[placementUid] === 'matrix' && isMatrixCraft5Payload(raw) && Object.keys(raw.entries).length) {
                        throw new MatrixCopyError('matrixNestedContent');
                    }
                    next[placementUid] = kinds[placementUid] === 'hosted' && isHostedEnvelope(raw) ? walk(raw) : raw;
                }
                attrs.fieldSlots = next;
            }
        }
        const content = Array.isArray(node.content)
            ? node.content.map((child) => (child && typeof child === 'object' ? walk(child as CanonicalNode) : child))
            : node.content;
        return {
            ...node,
            ...(node.attrs ? { attrs } : {}),
            ...(content !== undefined ? { content } : {}),
        } as CanonicalNode;
    };
    return walk(document);
}

/**
 * A saved Block keeps its Matrix rows on its MatrixAnchor rather than in
 * fieldSlots, and a copy can't keep that anchor. Fill each anchored Matrix slot
 * the Block hasn't captured yet from the live widget, so copies of untouched
 * rows still carry them, and prepare every copied Matrix value to be saved as
 * new rows. Blocks in hosted Vizy documents are anchored the same way.
 */
export function captureAnchoredMatrixSlots<T>(input: T, schema: IdentitySchema, read: MatrixCopyReader): T {
    const walkNode = (node: CanonicalNode, ancestors: readonly HostedAncestor[]): CanonicalNode => {
        let attrs = node.attrs as Record<string, unknown> | undefined;

        if (node.type === 'vizyBlock' && attrs) {
            const blockUid = String(attrs.blockUid ?? '');
            const kinds = schema[String(attrs.blockTypeUid)]?.fieldSlotKinds ?? {};
            const anchored = typeof attrs.matrixAnchorUid === 'string' && attrs.matrixAnchorUid !== '';
            // PHP can encode an empty slot map as [].
            const current = attrs.fieldSlots;
            const slots: Record<string, unknown> = current && typeof current === 'object' && !Array.isArray(current)
                ? { ...(current as Record<string, unknown>) }
                : {};
            let changed = false;
            for (const [placementUid, kind] of Object.entries(kinds)) {
                if (kind === 'matrix' && (anchored || placementUid in slots)) {
                    // A flushed value is the author's latest edit. The read still checks the widget.
                    const flushed = placementUid in slots;
                    const live = read(blockUid, placementUid, { ancestors, flushed });
                    const value = flushed ? slots[placementUid] : live;
                    if (value === undefined) continue;
                    slots[placementUid] = prepareMatrixValueForCopy(value, schema);
                    changed = true;
                } else if (kind === 'hosted' && isHostedEnvelope(slots[placementUid])) {
                    slots[placementUid] = walkNode(
                        slots[placementUid] as CanonicalNode,
                        [...ancestors, { blockUid, placementUid }],
                    );
                    changed = true;
                }
            }
            if (changed) attrs = { ...attrs, fieldSlots: slots };
        }

        const content = Array.isArray(node.content)
            ? node.content.map((child) => (
                child && typeof child === 'object'
                    ? walkNode(child as CanonicalNode, ancestors)
                    : child
            ))
            : node.content;

        return {
            ...node,
            ...(attrs ? { attrs } : {}),
            ...(content !== undefined ? { content } : {}),
        } as CanonicalNode;
    };

    if (input && typeof input === 'object' && !Array.isArray(input)) {
        return walkNode(input as unknown as CanonicalNode, []) as T;
    }
    return input;
}

/** How the copy reader reaches a Vizy editor's mounted Block fields. */
export interface CopyHostAccess<E> {
    record(editor: E, blockUid: string): FieldHostRecord | undefined;
    wrapper(editor: E, record: FieldHostRecord, wrapperId: string): HTMLElement | null;
    nestedEditor(wrapper: HTMLElement): E | null;
}

function locatePlacement<E>(
    access: CopyHostAccess<E>,
    editor: E,
    blockUid: string,
    placementUid: string,
): { metadata: FieldMetadata; wrapper: HTMLElement | null } {
    const record = access.record(editor, blockUid);
    if (record?.status !== 'mounted' || !record.response) throw new MatrixCopyError('matrixFieldsNotLoaded');
    const metadata = record.response.fields.find((field) => field.fieldLayoutElementUid === placementUid);
    if (!metadata) throw new MatrixCopyError('matrixFieldsNotLoaded');
    // A mounted placement without a wrapper is hidden by its layout conditions.
    return { metadata, wrapper: access.wrapper(editor, record, metadata.wrapperId) };
}

/**
 * Reads a Block's live Matrix value for a copy, following hosted Vizy placements
 * to the nested editor that mounts the Block. A hidden Matrix field is skipped
 * when the server reported it has no rows, and refused otherwise. A Matrix field
 * the author can't edit is refused when it has rows.
 */
export function readMatrixForCopy<E>(
    root: E,
    access: CopyHostAccess<E>,
    blockUid: string,
    placementUid: string,
    ancestors: readonly HostedAncestor[],
    flushed: boolean,
): JsonValue | undefined {
    try {
        let editor = root;
        for (const ancestor of ancestors) {
            const { wrapper } = locatePlacement(access, editor, ancestor.blockUid, ancestor.placementUid);
            if (!wrapper) throw new MatrixCopyError('matrixHiddenHostedField');
            const nested = access.nestedEditor(wrapper);
            if (!nested) throw new MatrixCopyError('matrixFieldsNotLoaded');
            editor = nested;
        }
        const { metadata, wrapper } = locatePlacement(access, editor, blockUid, placementUid);
        if (!wrapper) {
            if (metadata.matrixHasRows === false) return undefined;
            throw new MatrixCopyError('matrixHiddenField');
        }
        // A field the author can't edit renders its rows without inputs to read.
        if (metadata.matrixEditable === false && metadata.matrixHasRows !== false) {
            throw new MatrixCopyError('matrixReadOnlyField');
        }
        const value = readMatrixWidgetForCopy(wrapper, metadata.adapterId);
        return flushed ? undefined : value;
    } catch (error) {
        // A flushed value is copied as it is when its widget can't be checked.
        if (flushed && error instanceof MatrixCopyError && error.code !== 'matrixNestedContent') return undefined;
        throw error;
    }
}
