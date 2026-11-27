/** The parts of Craft's MatrixInput that a paste uses. */
export interface MatrixInputLike {
    settings: {
        fieldId: number;
        ownerId: number;
        ownerElementType: string;
        siteId: number;
        namespace: string;
        staticEntries?: boolean;
    };
    elementEditor?: { pause(): Promise<void> | void; resume(): void } | null;
    $entriesContainer: JQueryLike;
    $pasteBtn?: JQueryLike | null;
    entrySort?: { addItems(items: JQueryLike): void } | null;
    entrySelect?: { addItems(items: JQueryLike): void } | null;
    canPaste(elementInfo: CopiedElement[]): boolean;
    trigger(event: string, data?: Record<string, unknown>): void;
    updateAddEntryBtn(): void;
}

export interface CopiedElement {
    type: string;
    id: number;
    siteId?: number;
    data?: { entryTypeId?: number };
}

interface JQueryLike {
    addClass(name: string): JQueryLike;
    removeClass(name: string): JQueryLike;
    insertBefore(target: unknown): JQueryLike;
    appendTo(target: unknown): JQueryLike;
    children(selector: string): JQueryLike;
}

interface CreateEntryResponse {
    blockHtml: string;
    headHtml: string;
    bodyHtml: string;
}

interface CraftForPaste {
    MatrixInput?: {
        prototype: { pasteEntries(this: MatrixInputLike, $before?: unknown): Promise<void>; __vizyPaste?: boolean };
        Entry: new (input: MatrixInputLike, $entry: JQueryLike) => unknown;
    };
    cp?: {
        getCopiedElements?: () => CopiedElement[];
        displayError?: (message?: string) => void;
        announce?: (message: string) => void;
    };
    sendActionRequest?: <T>(method: string, action: string, config: { data?: unknown }) => Promise<{ data: T }>;
    appendHeadHtml?: (html: string) => Promise<void> | void;
    appendBodyHtml?: (html: string) => Promise<void> | void;
    initUiElements?: (container: unknown) => void;
    t?: (category: string, message: string) => string;
}

const VIZY_BLOCK_CLASS = 'verbb\\vizy\\elements\\Block';

/**
 * A Vizy Block's own Matrix input: owned by the Block and namespaced under its
 * signed placement. A Matrix field nested in one of its rows is owned by the row
 * entry, and keeps Craft's Paste, as Vizy's create-entry interception does.
 */
export function isVizyMatrixInput(input: MatrixInputLike): boolean {
    return input.settings?.ownerElementType === VIZY_BLOCK_CLASS
        && String(input.settings?.namespace ?? '').startsWith('vizyHost[');
}

/**
 * Craft 5.9 and 5.10 bind Paste by method name, so the click event arrives as the
 * first argument. Only a jQuery collection with an element is an insertion point.
 */
function insertionPoint(value: unknown): JQueryLike | null {
    const candidate = value as { jquery?: string; length?: number } | null;
    return candidate && typeof candidate.jquery === 'string' && (candidate.length ?? 0) > 0
        ? value as JQueryLike
        : null;
}

/**
 * One `matrix/create-entry` request per copied entry. Vizy answers these with
 * render-only rows, as it does for a row's Duplicate action, so the pasted rows
 * are saved with the entry rather than straight away.
 */
export function pasteEntryRequests(input: MatrixInputLike, copied: readonly CopiedElement[]): Array<Record<string, unknown>> {
    return copied.map((element) => ({
        fieldId: input.settings.fieldId,
        entryTypeId: element.data?.entryTypeId,
        ownerId: input.settings.ownerId,
        ownerElementType: input.settings.ownerElementType,
        siteId: input.settings.siteId,
        namespace: input.settings.namespace,
        staticEntries: input.settings.staticEntries ?? false,
        duplicate: element.id,
    }));
}

async function pasteIntoVizyMatrix(craft: CraftForPaste, input: MatrixInputLike, before: unknown): Promise<void> {
    const $before = insertionPoint(before);
    const copied = craft.cp?.getCopiedElements?.() ?? [];
    if (!copied.length || !input.canPaste(copied) || !craft.sendActionRequest || !window.$) return;
    craft.cp?.announce?.(craft.t?.('app', 'Loading') ?? 'Loading');
    input.$pasteBtn?.addClass('loading');
    let paused = false;
    try {
        const responses: CreateEntryResponse[] = [];
        for (const data of pasteEntryRequests(input, copied)) {
            const response = await craft.sendActionRequest<CreateEntryResponse>('POST', 'matrix/create-entry', { data });
            responses.push(response.data);
        }
        await input.elementEditor?.pause();
        paused = true;
        for (const data of responses) {
            // The same steps as Craft's own Paste, after its render-blocks request.
            const $entry = (window.$ as unknown as (html: string) => JQueryLike)(data.blockHtml);
            if ($before) {
                $entry.insertBefore($before);
            } else {
                $entry.appendTo(input.$entriesContainer);
            }
            await craft.appendHeadHtml?.(data.headHtml);
            await craft.appendBodyHtml?.(data.bodyHtml);
            craft.initUiElements?.($entry.children('.fields'));
            if (craft.MatrixInput) new craft.MatrixInput.Entry(input, $entry);
            input.trigger('entryAdded', { $entry });
            input.entrySort?.addItems($entry);
            input.entrySelect?.addItems($entry);
        }
        input.updateAddEntryBtn();
    } catch (error) {
        const message = (error as { response?: { data?: { message?: string } } })?.response?.data?.message;
        craft.cp?.displayError?.(message);
    } finally {
        input.$pasteBtn?.removeClass('loading');
        if (paused) input.elementEditor?.resume();
    }
}

/**
 * Install before a mount's or refresh's body HTML runs, so Matrix inputs created
 * by it bind the override even on Craft versions that bind Paste by name.
 *
 * Craft's Paste duplicates the copied entries onto the Matrix input's owner
 * straight away. Inside a Vizy Block that owner is the live MatrixAnchor, so the
 * rows went live before the entry was saved and stayed after Discard. Route those
 * pastes through Vizy's render-only create-entry path instead. Other Matrix
 * inputs keep Craft's own Paste.
 */
export function installVizyMatrixPaste(): void {
    const craft = window.Craft as CraftForPaste | undefined;
    const prototype = craft?.MatrixInput?.prototype;
    if (!craft || !prototype || prototype.__vizyPaste) return;
    const original = prototype.pasteEntries;
    prototype.pasteEntries = function (this: MatrixInputLike, $before: unknown = null): Promise<void> {
        return isVizyMatrixInput(this) ? pasteIntoVizyMatrix(craft, this, $before) : original.call(this, $before);
    };
    prototype.__vizyPaste = true;
}
