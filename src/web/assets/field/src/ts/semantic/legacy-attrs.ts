import { Extension, Mark } from '@tiptap/core';
import type { Node as ProseMirrorNode, Schema } from '@tiptap/pm/model';
import { Plugin, type Transaction } from '@tiptap/pm/state';
import { ReplaceStep } from '@tiptap/pm/transform';
import type { CanonicalNode, JsonValue } from '../types';

/**
 * Attributes Vizy 3 stored that the editor schema doesn't declare: the `class` and `data-*`
 * attributes Vizy 3 custom formatting buttons added to nodes and marks, an image's `transform`,
 * and a table cell's pixel `colwidth`.
 *
 * ProseMirror keeps only declared attributes, so loading a document dropped these, and the next
 * edit saved the content without them while the front end still renders them. On the way in they
 * move somewhere the editor keeps, and on the way out they're put back as they were stored. Any
 * other undeclared attribute is still dropped on the first edit, as before.
 *
 * - Nodes hold them in one declared attribute, `vizyLegacyAttrs`.
 * - Marks get a companion `vizyLegacyMarkAttrs` mark on the same text, naming the mark it belongs
 *   to. A separate mark leaves every other mark's attributes as they were.
 *
 * Only `adaptCanonicalForEditor()` creates either. Pasted and dropped Vizy content has them
 * removed, so a clipboard can't add attributes to stored content.
 */
export const LEGACY_ATTRS = 'vizyLegacyAttrs';
export const LEGACY_MARK = 'vizyLegacyMarkAttrs';

type Attrs = Record<string, JsonValue>;
type CanonicalMark = NonNullable<CanonicalNode['marks']>[number];

// The node types Vizy 3 content can hold. Block, layout and identity-bearing types keep their own
// attribute contracts.
const LEGACY_NODE_TYPES = [
    'paragraph', 'heading', 'blockquote', 'codeBlock', 'bulletList', 'orderedList', 'listItem',
    'horizontalRule', 'hardBreak', 'image', 'iframe', 'mediaEmbed',
    'table', 'tableRow', 'tableCell', 'tableHeader',
];

// Vizy 3 stored a pixel `colwidth` on table cells. The editor declares it for column resizing, but
// it's editor-only state that's never saved for Vizy 4 content, so a stored one can only be legacy.
const LEGACY_DECLARED_ATTRS: Record<string, string[]> = {
    tableCell: ['colwidth'],
    tableHeader: ['colwidth'],
};

// Vizy 3 image nodes kept their transform handle here.
const LEGACY_TYPE_ATTRS: Record<string, string[]> = {
    image: ['transform'],
};

/** Whether a stored attribute is one Vizy 3 wrote, and so may be carried for this type. */
function carriable(type: string, key: string): boolean {
    return key === 'class'
        || key.startsWith('data-')
        || (LEGACY_TYPE_ATTRS[type] ?? []).includes(key)
        || (LEGACY_DECLARED_ATTRS[type] ?? []).includes(key);
}

const record = (value: unknown): value is Attrs => value !== null && typeof value === 'object' && !Array.isArray(value);

function onlyCarriable(type: string, attrs: Attrs): Attrs {
    return Object.fromEntries(Object.entries(attrs).filter(([key]) => carriable(type, key)));
}

/**
 * ProseMirror splits a block by copying it, attributes included, unless the command names the new
 * block's attributes. TipTap only does that at the end of a block, so a split at the start or in the
 * middle leaves both halves sharing one legacy object. Keep it on the half with the original text:
 * the second half after a split at the start, otherwise the first.
 */
function releaseSplitCopies(transactions: readonly Transaction[], doc: ProseMirrorNode, tr: Transaction): Transaction | null {
    const split = transactions.some((transaction) => transaction.steps.some((step) => step instanceof ReplaceStep && step.slice.openStart > 0));

    if (!split) return null;

    const holders = new Map<unknown, Array<{ node: ProseMirrorNode; pos: number }>>();

    doc.descendants((node, pos) => {
        const legacy = node.attrs[LEGACY_ATTRS];
        if (record(legacy)) holders.set(legacy, [...(holders.get(legacy) ?? []), { node, pos }]);
    });

    let changed = false;

    for (const copies of holders.values()) {
        if (copies.length < 2) continue;

        const keep = copies.find((copy) => copy.node.content.size > 0) ?? copies[0];

        for (const copy of copies) {
            if (copy === keep) continue;
            tr.setNodeAttribute(copy.pos, LEGACY_ATTRS, null);
            changed = true;
        }
    }

    return changed ? tr : null;
}

export const LegacyAttributes = Extension.create({
    name: 'vizyLegacyAttributes',
    addGlobalAttributes: () => [{
        types: LEGACY_NODE_TYPES,
        attributes: {
            // Not rendered or parsed, and not copied onto a block split at the end of a legacy one.
            // Other splits are handled by releaseSplitCopies().
            [LEGACY_ATTRS]: { default: null, rendered: false, keepOnSplit: false },
        },
    }],
    addProseMirrorPlugins: () => [new Plugin({
        appendTransaction: (transactions, _oldState, newState) => releaseSplitCopies(transactions, newState.doc, newState.tr),
    })],
});

export const LegacyMarkAttributes = Mark.create({
    name: LEGACY_MARK,
    // One per legacy mark on the same text, such as a classed bold inside a link with data attributes.
    excludes: '',
    addAttributes: () => ({
        markType: { default: null, rendered: false },
        legacyAttrs: { default: null, rendered: false },
    }),
    parseHTML: () => [],
    renderHTML: () => ['span', 0],
});

/** Splits stored attrs into those the type declares and the legacy ones it can carry. */
function split(type: string, attrs: Attrs, declared: Readonly<Record<string, unknown>>): { kept: Attrs; legacy: Attrs } {
    const kept: Attrs = {};
    const legacy: Attrs = {};

    for (const [key, value] of Object.entries(attrs)) {
        // A stored attribute using the reserved name would otherwise be read as carried data.
        if (key === LEGACY_ATTRS) continue;

        if (!Object.hasOwn(declared, key)) {
            if (carriable(type, key)) legacy[key] = structuredClone(value);
            continue;
        }

        kept[key] = value;

        if ((LEGACY_DECLARED_ATTRS[type] ?? []).includes(key) && value !== null) legacy[key] = structuredClone(value);
    }

    return { kept, legacy };
}

function carryNode(node: CanonicalNode, schema: Schema): void {
    const declared = schema.nodes[node.type]?.spec.attrs;

    if (!declared || !Object.hasOwn(declared, LEGACY_ATTRS) || !record(node.attrs)) return;

    const { kept, legacy } = split(node.type, node.attrs, declared);

    node.attrs = Object.keys(legacy).length ? { ...kept, [LEGACY_ATTRS]: legacy } : kept;
}

function carryMarks(node: CanonicalNode, schema: Schema): void {
    const carrier = schema.marks[LEGACY_MARK];

    if (!carrier || !node.marks) return;

    const carriers: CanonicalMark[] = [];

    for (const mark of node.marks) {
        const type = schema.marks[mark.type];

        // A mark that excludes all others, such as inline code, can't share its text.
        if (!type || !record(mark.attrs) || type.excludes(carrier) || carrier.excludes(type)) continue;

        const { kept, legacy } = split(mark.type, mark.attrs, type.spec.attrs ?? {});

        if (!Object.keys(legacy).length) continue;

        mark.attrs = kept;
        carriers.push({ type: LEGACY_MARK, attrs: { markType: mark.type, legacyAttrs: legacy } });
    }

    node.marks.push(...carriers);
}

/** Canonical → editor: move legacy attributes the schema can't hold to where the editor keeps them. */
export function carryLegacyAttrs(node: CanonicalNode, schema: Schema): CanonicalNode {
    carryNode(node, schema);
    carryMarks(node, schema);
    node.content?.forEach((child) => carryLegacyAttrs(child, schema));

    return node;
}

/**
 * Editor → canonical: removes the legacy attribute, and an attrs object it leaves empty (which
 * the node didn't have before), returning the legacy attributes it held for the caller to put back.
 */
export function takeLegacyAttrs(holder: { type: string; attrs?: Attrs }): Attrs | null {
    if (!record(holder.attrs) || !Object.hasOwn(holder.attrs, LEGACY_ATTRS)) return null;

    const { [LEGACY_ATTRS]: legacy, ...rest } = holder.attrs;

    if (Object.keys(rest).length) holder.attrs = rest;
    else delete holder.attrs;

    return record(legacy) ? onlyCarriable(holder.type, legacy) : null;
}

/**
 * Editor → canonical: puts each companion mark's attributes back on the mark it names, and drops
 * the companions. One whose mark was removed in the editor is dropped with it. The mark's own
 * attributes win over carried ones.
 */
export function restoreLegacyMarks(marks: CanonicalMark[]): CanonicalMark[] {
    const output = marks.filter((mark) => mark.type !== LEGACY_MARK).map((mark) => ({ ...mark }));

    for (const carrier of marks) {
        if (carrier.type !== LEGACY_MARK || !record(carrier.attrs) || !record(carrier.attrs.legacyAttrs)) continue;

        const target = output.find((mark) => mark.type === carrier.attrs?.markType);

        if (target) target.attrs = { ...onlyCarriable(target.type, structuredClone(carrier.attrs.legacyAttrs)), ...target.attrs };
    }

    return output;
}

/** Removes legacy attributes and companion marks from pasted or dropped slice content. An empty slice's JSON is null. */
export function stripLegacyCarriers<T extends { content?: unknown } | null>(slice: T): T {
    const strip = (value: unknown): void => {
        if (!record(value)) return;

        const node = value as { attrs?: unknown; marks?: unknown; content?: unknown };

        if (record(node.attrs) && Object.hasOwn(node.attrs, LEGACY_ATTRS)) delete node.attrs[LEGACY_ATTRS];
        if (Array.isArray(node.marks)) node.marks = node.marks.filter((mark) => !record(mark) || mark.type !== LEGACY_MARK);
        if (Array.isArray(node.content)) node.content.forEach(strip);
    };

    if (slice && Array.isArray(slice.content)) slice.content.forEach(strip);

    return slice;
}
