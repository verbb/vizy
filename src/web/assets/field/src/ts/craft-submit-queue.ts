import { blockConflictedSubmit, pendingFullPageSave, saveAction, submitAction, submitFullPage } from './craft-conflicts';

interface SubmitEventLike {
    type: string;
    customTrigger?: { data(name: string): unknown };
    saveShortcut?: boolean;
    autosave?: boolean;
    submitter?: HTMLElement | null;
    preventDefault(): void;
    stopImmediatePropagation(): void;
}

interface CraftQueuedEditor {
    isFullPage?: boolean;
    queue?: {
        running: boolean;
        unshift(job: () => Promise<void>): Promise<void>;
    };
    failed?: boolean;
}

interface CraftJQuery {
    (target: HTMLFormElement): {
        data(key: string): unknown;
        trigger(event: SubmitEventLike): void;
    };
    Event(type: string, properties: Record<string, unknown>): SubmitEventLike;
    event: {
        special: {
            submit?: {
                preDispatch?: (this: HTMLFormElement, event: SubmitEventLike) => unknown;
            };
        };
    };
}

/** A Craft class that saves its form from `handleSubmit()`. */
interface CraftSaveHandler {
    $container?: ArrayLike<HTMLElement>;
    handleSubmit?: (this: CraftSaveHandler, event: SubmitEventLike) => unknown;
}

/** How long a save waits before telling the author why. */
const PASTE_NOTICE_MS = 1_000;
/** How long a save waits before it pastes the Block without its rendered fields. */
const PASTE_LIMIT_MS = 10_000;
const awaitingPaste = new WeakSet<HTMLFormElement>();

/**
 * A pasted Block isn't in the document until its fields have rendered, so a save
 * before then would leave it out, and lose a Block that was cut and pasted. Hold
 * the save until then, and call `resume` once the Block is in the document.
 */
function holdForPastes(form: HTMLFormElement, event: SubmitEventLike, resume: () => void): boolean {
    // Includes Vizy fields inside Blocks and Matrix rows.
    const editors = [...form.querySelectorAll('vizy-editor')].filter((editor) => (editor.pendingPastes ?? null) !== null);
    if (!editors.length && !awaitingPaste.has(form)) return false;
    // Discarding or deleting an element doesn't save its content.
    if (submitAction(form, event)?.startsWith('elements/') && !saveAction(form, event)) return false;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (awaitingPaste.has(form)) return true;
    awaitingPaste.add(form);
    const notice = window.setTimeout(() => {
        const message = 'Waiting for a pasted block to finish loading before saving.';
        const cp = (window.Craft as { cp?: { displayNotice?(message: string): void } } | undefined)?.cp;
        cp?.displayNotice?.(window.Craft?.t?.('vizy', message) ?? message);
    }, PASTE_NOTICE_MS);
    // A request that never returns must not block saving. The Block still has its
    // content, so it's saved, and it reports its own loading error if it has one.
    const limit = window.setTimeout(() => editors.forEach((editor) => editor.insertPendingPastes()), PASTE_LIMIT_MS);
    void Promise.all(editors.flatMap((editor) => editor.pendingPastes ?? [])).catch(() => [false]).then((inserted) => {
        window.clearTimeout(notice);
        window.clearTimeout(limit);
        awaitingPaste.delete(form);
        if (!form.isConnected) return;
        if (inserted.includes(false)) {
            // Don't save without a Block the author expects to be there. The
            // editor's notice says why it was refused, and they can save again.
            form.querySelector('[data-vizy-clipboard-status]:not([hidden])')?.scrollIntoView({ block: 'center' });
            return;
        }
        resume();
    });
    return true;
}

/**
 * Craft's slideout and Live Preview save shortcuts call these handlers directly,
 * without a submit event to hold.
 */
function holdDirectSaves(): void {
    const craft = window.Craft as unknown as Record<'ElementEditor' | 'CpScreenSlideout', { prototype: CraftSaveHandler } | undefined>;
    for (const Handler of [craft.ElementEditor, craft.CpScreenSlideout]) {
        const prototype = Handler?.prototype;
        const handleSubmit = prototype?.handleSubmit;
        if (!prototype || !handleSubmit) continue;
        prototype.handleSubmit = function(event) {
            const form = this.$container?.[0];
            if (form instanceof HTMLFormElement && holdForPastes(form, event, () => this.handleSubmit?.(event))) return;
            return handleSubmit.call(this, event);
        };
    }
}

/**
 * Craft cancels autosave before publishing. Cancellation can arrive after the
 * server commits, losing the acknowledgement containing Vizy's new storage token.
 * Wait for Craft's whole queue job (including draft identity reconciliation), then
 * let its original submit handlers serialize the current fields and publish.
 */
export function installCraftSubmitQueue(): void {
    const craft = window.Craft as (typeof window.Craft & { __vizySubmitQueue?: boolean });
    if (!craft || craft.__vizySubmitQueue) return;
    const $ = window.$ as CraftJQuery | undefined;
    if (!$?.event?.special || !$.Event) return;
    // Field-layout updates can evaluate the asset again in the same page. Share
    // this guard across evaluations so separate queues cannot defer each other.
    craft.__vizySubmitQueue = true;
    const pending = new WeakSet<HTMLFormElement>();
    const replaying = new WeakSet<HTMLFormElement>();
    // Preserve Craft's action/shortcut flags. Reusing the cancelled event would
    // also reuse its stopped-propagation state and skip Craft's submit handler.
    const resumeEvent = (event: SubmitEventLike): SubmitEventLike => $.Event('submit', {
        customTrigger: event.customTrigger,
        saveShortcut: event.saveShortcut,
        autosave: event.autosave,
        submitter: event.submitter,
    });
    const resubmit = (form: HTMLFormElement, event: SubmitEventLike): void => {
        if (event instanceof SubmitEvent) {
            form.requestSubmit(event.submitter?.isConnected ? event.submitter : null);
        } else {
            $(form).trigger(resumeEvent(event));
        }
    };
    const defer = (form: HTMLFormElement, event: SubmitEventLike): boolean => {
        if (!form.querySelector('vizy-editor')) return false;
        if (blockConflictedSubmit(form, event)) return true;
        if (holdForPastes(form, event, () => resubmit(form, event))) return true;
        // Destructive actions such as deleting a provisional draft already run
        // inside Craft's queue. Deferring them onto that same queue deadlocks.
        if (!saveAction(form, event)) return false;
        if (replaying.has(form)) return submitFullPage(form, event);
        const editor = $(form).data('elementEditor') as CraftQueuedEditor | undefined;
        const queue = editor?.queue;
        // Full-page saves also own a queue job when initially idle, so a late
        // native form check cannot overlap their recoverable AJAX publication.
        if (!queue || (!editor?.isFullPage && !queue.running && !pending.has(form))) return submitFullPage(form, event);
        event.preventDefault();
        event.stopImmediatePropagation();
        if (pending.has(form) || !queue) return true;
        pending.add(form);
        const waitingForAutosave = queue.running;
        const resume = resumeEvent(event);
        void queue.unshift(async () => {
            try {
                // A failure in the autosave we waited for vetoes this attempt.
                // An explicit later Save from an idle failed editor is a retry.
                if (!form.isConnected || (waitingForAutosave && editor?.failed)) return;
                replaying.add(form);
                $(form).trigger(resume);
                // jQuery trigger() does not await async submit handlers. Keep
                // queued checks behind publication; failures restore the form
                // before releasing this job, and success pauses for navigation.
                await pendingFullPageSave(form);
            } finally {
                replaying.delete(form);
                pending.delete(form);
            }
        }).catch((error: unknown) => {
            pending.delete(form);
            console.error('[Vizy] Could not finish autosave before submitting', error);
        });
        return true;
    };

    holdDirectSaves();

    // Craft uses jQuery-triggered submits for its buttons and save shortcut; those
    // bypass native listeners. preDispatch also covers editors created later in a
    // Matrix row or slideout, without replacing their handlers or action routing.
    const special = $.event.special.submit ??= {};
    const previous = special.preDispatch;
    special.preDispatch = function(event) {
        if (previous?.call(this, event) === false) return false;
        if (this instanceof HTMLFormElement && defer(this, event)) return false;
    };
    // Native submits must be held before individual fields mint a new submission
    // generation, otherwise the in-flight acknowledgement would be superseded.
    document.addEventListener('submit', (event) => {
        if (event.target instanceof HTMLFormElement) defer(event.target, event as SubmitEvent);
    }, true);
}
