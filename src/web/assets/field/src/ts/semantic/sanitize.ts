import type { CanonicalNode, JsonValue } from '../types';
import { columnWidthTotal, isUuid } from './attrs';
import { restoreLegacyMarks, takeLegacyAttrs } from './legacy-attrs';

const FORBIDDEN_LINK_ATTRS = new Set(['href', 'target']);
const FORBIDDEN_IMAGE_ATTRS = new Set(['src', 'width', 'height']);
const FORBIDDEN_CELL_ATTRS = new Set(['colwidth']);

function stripAttrs(attrs: Record<string, JsonValue>, forbidden: Set<string>): Record<string, JsonValue> {
    const output: Record<string, JsonValue> = {};
    for (const [key, value] of Object.entries(attrs)) {
        if (!forbidden.has(key)) output[key] = value;
    }
    return output;
}

function sanitizeMarks(marks: CanonicalNode['marks']): CanonicalNode['marks'] {
    if (!marks) return marks;
    // Legacy mark attributes the editor couldn't hold go back first, so they're stripped like any other.
    return restoreLegacyMarks(marks).map((mark) => {
        if (mark.type !== 'link' || !mark.attrs) return mark;
        return { ...mark, attrs: stripAttrs(mark.attrs as Record<string, JsonValue>, FORBIDDEN_LINK_ATTRS) };
    });
}

// Text nodes that lost a legacy companion mark on the way out.
const releasedText = new WeakSet<CanonicalNode>();

/**
 * Text that kept a legacy companion mark after its own mark was removed stays a separate text node
 * in the editor. Once the companion is gone, join it to a neighbour with the same marks, as
 * ProseMirror would have. Other text is left as it is.
 */
function joinReleasedText(content: CanonicalNode[]): CanonicalNode[] {
    const output: CanonicalNode[] = [];
    for (const child of content) {
        const previous = output[output.length - 1];
        if (
            previous?.type === 'text' && child.type === 'text'
            && (releasedText.has(previous) || releasedText.has(child))
            && JSON.stringify(previous.marks ?? []) === JSON.stringify(child.marks ?? [])
        ) {
            const joined = { ...previous, text: `${previous.text}${child.text}` };
            releasedText.add(joined);
            output[output.length - 1] = joined;
            continue;
        }
        output.push(child);
    }
    return output;
}

function sanitizeNode(node: CanonicalNode, path: string): CanonicalNode {
    const output: CanonicalNode = { ...node };
    const legacy = takeLegacyAttrs(output);
    if (output.marks) {
        const count = output.marks.length;
        output.marks = sanitizeMarks(output.marks);
        if (output.marks && output.marks.length !== count) {
            releasedText.add(output);
            // ProseMirror omits an empty mark set, which is what's left when only legacy companions were there.
            if (!output.marks.length) delete output.marks;
        }
    }

    if (output.type === 'image') {
        const attrs = (output.attrs ?? {}) as Record<string, JsonValue>;
        const cleaned = stripAttrs(attrs, FORBIDDEN_IMAGE_ATTRS);
        const assetUid = cleaned.assetUid;
        if (typeof assetUid !== 'string' || !isUuid(assetUid)) {
            throw new Error(`semanticImageMissingAssetUid at ${path}`);
        }
        output.attrs = cleaned;
    }

    if (output.type === 'table') {
        const attrs = (output.attrs ?? {}) as Record<string, JsonValue>;
        const widths = attrs.columnWidths;
        if (widths !== undefined && widths !== null) {
            if (!Array.isArray(widths)) throw new Error(`semanticTableInvalidColumnWidths at ${path}`);
            const numeric = widths.map((value) => Number.parseInt(String(value), 10));
            if (numeric.some((value) => !Number.isInteger(value) || value < 1)) {
                throw new Error(`semanticTableInvalidColumnWidths at ${path}`);
            }
            if (columnWidthTotal(numeric) !== 1000) {
                throw new Error(`semanticTableColumnWidthTotal at ${path}`);
            }
            output.attrs = { ...attrs, columnWidths: numeric };
        }
    }

    if (output.type === 'tableCell' || output.type === 'tableHeader') {
        if (output.attrs) {
            output.attrs = stripAttrs(output.attrs as Record<string, JsonValue>, FORBIDDEN_CELL_ATTRS);
        }
    }

    // Legacy attributes the editor couldn't hold go back as they were, under the editor's own. A
    // legacy cell `colwidth` is kept, because it's stored content rather than the editor's resize state.
    if (legacy) {
        output.attrs = { ...legacy, ...output.attrs };
    }

    if (output.content) {
        output.content = joinReleasedText(output.content.map((child, index) => sanitizeNode(child, `${path}.content[${index}]`)));
    }
    return output;
}

/** Strip editor-only attrs and enforce semantic invariants before persistence. */
export function sanitizeSemanticNodes(input: CanonicalNode): CanonicalNode {
    return sanitizeNode(structuredClone(input), '$');
}
