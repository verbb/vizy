import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { installCraftSubmitQueue } from '../../src/web/assets/field/src/ts/craft-submit-queue';

type TestEvent = ReturnType<typeof makeEvent>;
const makeEvent = (properties: Record<string, unknown> = {}) => ({
    type: 'submit',
    preventDefault: vi.fn(),
    stopImmediatePropagation: vi.fn(),
    ...properties,
});
const previous = vi.fn();
const special = { submit: { preDispatch: previous as (this: HTMLFormElement, event: TestEvent) => unknown } };
const replayed = vi.fn();
const editors = new WeakMap<HTMLFormElement, { queue: typeof queue; failed: boolean; isFullPage?: boolean }>();
let jobs: Array<() => Promise<void>> = [];
const queue = {
    running: true,
    unshift: vi.fn((job: () => Promise<void>) => {
        jobs.unshift(job);
        return Promise.resolve();
    }),
};
const jquery = Object.assign((form: HTMLFormElement) => ({
    data: () => editors.get(form),
    trigger: (event: TestEvent) => {
        if (special.submit.preDispatch.call(form, event) !== false) replayed(form, event);
    },
}), {
    event: { special },
    Event: (_type: string, properties: Record<string, unknown>) => makeEvent(properties),
});

function form(vizy = true) {
    const element = document.createElement('form');
    if (vizy) element.innerHTML = '<input name="action" value="elements/save"><vizy-editor></vizy-editor><vizy-editor></vizy-editor>';
    document.body.append(element);
    editors.set(element, { queue, failed: false });
    return element;
}

// Craft's slideout and Live Preview save shortcuts call this without a submit event.
const directSave = vi.fn();
class ElementEditor {
    constructor(readonly $container: HTMLFormElement[]) {}
    handleSubmit(event: TestEvent) { directSave(this, event); }
}
const displayNotice = vi.fn();

beforeAll(() => {
    window.Craft = { ElementEditor, cp: { displayNotice } } as unknown as typeof window.Craft;
    window.$ = jquery as unknown as typeof window.$;
    installCraftSubmitQueue();
    // Craft can evaluate the entry asset again when it replaces field layouts.
    installCraftSubmitQueue();
});
beforeEach(() => {
    document.body.replaceChildren();
    jobs = [];
    queue.running = true;
    delete window.Craft!.sendActionRequest;
    vi.clearAllMocks();
});

describe('Craft submission queue', () => {
    it('waits once for all fields, coalesces clicks and preserves Craft action flags', async () => {
        const element = form();
        const trigger = { action: 'elements/apply-draft' };
        const event = makeEvent({ customTrigger: trigger, saveShortcut: true, autosave: false });
        expect(special.submit.preDispatch.call(element, event)).toBe(false);
        expect(special.submit.preDispatch.call(element, makeEvent())).toBe(false);
        expect(event.preventDefault).toHaveBeenCalled();
        expect(replayed).not.toHaveBeenCalled();
        expect(jobs).toHaveLength(1);
        await jobs.shift()!();
        expect(replayed).toHaveBeenCalledExactlyOnceWith(element, expect.objectContaining({
            customTrigger: trigger, saveShortcut: true, autosave: false,
        }));
        expect(jobs).toHaveLength(0);
    });

    it('captures native submission before fields supersede the autosave generation', async () => {
        const element = form();
        const fieldSubmit = vi.fn();
        element.addEventListener('submit', fieldSubmit, true);
        const event = new SubmitEvent('submit', { bubbles: true, cancelable: true });
        element.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(fieldSubmit).not.toHaveBeenCalled();
        await jobs.shift()!();
        expect(replayed).toHaveBeenCalledOnce();
    });

    it('leaves idle editors and forms without Vizy to their existing handlers', () => {
        expect(special.submit.preDispatch.call(form(false), makeEvent())).toBeUndefined();
        queue.running = false;
        expect(special.submit.preDispatch.call(form(), makeEvent())).toBeUndefined();
        expect(jobs).toHaveLength(0);
        expect(previous).toHaveBeenCalledTimes(2);
    });

    it('lets Craft discard a provisional draft while its queue is running', () => {
        const element = form();
        const action = document.createElement('input');
        action.name = 'action';
        action.value = 'elements/delete-draft';
        element.append(action);
        const event = makeEvent();
        expect(special.submit.preDispatch.call(element, event)).toBeUndefined();
        expect(event.preventDefault).not.toHaveBeenCalled();
        expect(jobs).toHaveLength(0);
    });

    it('honours an existing submit veto', () => {
        previous.mockReturnValueOnce(false);
        expect(special.submit.preDispatch.call(form(), makeEvent())).toBe(false);
        expect(jobs).toHaveLength(0);
    });

    it('retains the form when autosave fails and allows a later retry', async () => {
        const element = form();
        special.submit.preDispatch.call(element, makeEvent());
        editors.get(element)!.failed = true;
        await jobs.shift()!();
        expect(replayed).not.toHaveBeenCalled();
        editors.get(element)!.failed = false;
        special.submit.preDispatch.call(element, makeEvent());
        await jobs.shift()!();
        expect(replayed).toHaveBeenCalledOnce();
    });

    it('does not submit a closed slideout', async () => {
        const element = form();
        special.submit.preDispatch.call(element, makeEvent());
        element.remove();
        await jobs.shift()!();
        expect(replayed).not.toHaveBeenCalled();
    });

    describe('while a pasted Block is loading', () => {
        // The second field on the page, so every field is checked.
        const paste = (element: HTMLFormElement, field = 1) => {
            let settle!: (inserted: boolean) => void;
            const editor = element.querySelectorAll('vizy-editor').item(field) as unknown as {
                pendingPastes: Promise<boolean> | null;
                insertPendingPastes(): void;
            };
            editor.insertPendingPastes = () => settle(true);
            editor.pendingPastes = new Promise<boolean>((resolve) => { settle = resolve; }).then((inserted) => {
                editor.pendingPastes = null;
                return inserted;
            });
            return async (inserted = true) => {
                settle(inserted);
                await new Promise((resolve) => setTimeout(resolve, 0));
            };
        };
        const setAction = (element: HTMLFormElement, action: string) => {
            element.querySelector('input')!.value = action;
        };

        // Globals, Commerce and other element types don't save through Craft's element actions.
        for (const action of ['elements/save', 'globals/save-content']) {
            it(`holds ${action} until the Block is in the document`, async () => {
                const element = form();
                setAction(element, action);
                queue.running = false;
                const land = paste(element);
                const event = makeEvent({ saveShortcut: true, autosave: false });
                expect(special.submit.preDispatch.call(element, event)).toBe(false);
                expect(special.submit.preDispatch.call(element, makeEvent())).toBe(false);
                expect(event.preventDefault).toHaveBeenCalled();
                expect(event.stopImmediatePropagation).toHaveBeenCalled();
                expect(replayed).not.toHaveBeenCalled();
                await land();
                expect(replayed).toHaveBeenCalledExactlyOnceWith(element, expect.objectContaining({
                    saveShortcut: true, autosave: false,
                }));
            });
        }

        it('resubmits a native submit with the button that was clicked', async () => {
            const element = form();
            queue.running = false;
            const button = document.createElement('button');
            element.append(button);
            const requestSubmit = vi.spyOn(element, 'requestSubmit').mockImplementation(() => undefined);
            const land = paste(element);
            const event = new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button });
            element.dispatchEvent(event);
            expect(event.defaultPrevented).toBe(true);
            await land();
            expect(requestSubmit).toHaveBeenCalledExactlyOnceWith(button);
        });

        it('waits again for a Block pasted while the save was held for an autosave', async () => {
            const element = form();
            special.submit.preDispatch.call(element, makeEvent());
            const land = paste(element);
            await jobs.shift()!();
            expect(replayed).not.toHaveBeenCalled();
            queue.running = false;
            await land();
            expect(replayed).toHaveBeenCalledOnce();
        });

        it('cancels the save when the Block is refused, and allows a later one', async () => {
            const element = form();
            queue.running = false;
            const land = paste(element);
            special.submit.preDispatch.call(element, makeEvent());
            await land(false);
            expect(replayed).not.toHaveBeenCalled();
            expect(special.submit.preDispatch.call(element, makeEvent())).toBeUndefined();
        });

        it('does not submit a slideout closed in the meantime', async () => {
            const element = form();
            queue.running = false;
            const land = paste(element);
            special.submit.preDispatch.call(element, makeEvent());
            element.remove();
            await land();
            expect(replayed).not.toHaveBeenCalled();
        });

        it('waits for every field on the page', async () => {
            const element = form();
            queue.running = false;
            const [first, second] = [paste(element, 0), paste(element, 1)];
            special.submit.preDispatch.call(element, makeEvent());
            await first();
            expect(replayed).not.toHaveBeenCalled();
            await second();
            expect(replayed).toHaveBeenCalledOnce();
        });

        it('holds a save shortcut that skips the submit event, including for a second paste', async () => {
            const element = form();
            const editor = new ElementEditor([element]);
            const event = makeEvent({ type: 'keydown' });
            const land = paste(element, 0);
            editor.handleSubmit(event);
            editor.handleSubmit(event);
            expect(event.preventDefault).toHaveBeenCalled();
            const landSecond = paste(element, 1);
            await land();
            expect(directSave).not.toHaveBeenCalled();
            await landSecond();
            expect(directSave).toHaveBeenCalledExactlyOnceWith(editor, event);
            editor.handleSubmit(event);
            expect(directSave).toHaveBeenCalledTimes(2);
        });

        it('tells the author why a save is waiting, then stops waiting', async () => {
            vi.useFakeTimers();
            try {
                const element = form();
                queue.running = false;
                paste(element);
                special.submit.preDispatch.call(element, makeEvent());
                await vi.advanceTimersByTimeAsync(900);
                expect(displayNotice).not.toHaveBeenCalled();
                await vi.advanceTimersByTimeAsync(200);
                expect(displayNotice).toHaveBeenCalledExactlyOnceWith('Waiting for a pasted block to finish loading before saving.');
                expect(replayed).not.toHaveBeenCalled();
                await vi.advanceTimersByTimeAsync(9_000);
                expect(replayed).toHaveBeenCalledOnce();
            } finally {
                vi.useRealTimers();
            }
        });

        it('does not hold Craft discarding a draft', () => {
            const element = form();
            setAction(element, 'elements/delete-draft');
            void paste(element);
            expect(special.submit.preDispatch.call(element, makeEvent())).toBeUndefined();
        });
    });

    for (const running of [false, true]) {
        it(`holds the ${running ? 'busy' : 'idle'} queue until a failed publication restores the form`, async () => {
            const element = form();
            queue.running = running;
            const editor = Object.assign(editors.get(element)!, {
                isFullPage: true, settings: {}, submittingForm: false,
                failed: !running,
                stopListeningForChanges: vi.fn(), listenForChanges: vi.fn(), trigger: vi.fn(),
                serializeForm: () => 'action=elements%2Fsave&title=Changed', prepareData: (data: string) => data,
            });
            let rejectSave!: (error: unknown) => void;
            window.Craft!.sendActionRequest = vi.fn(() => new Promise<never>((_, reject) => { rejectSave = reject; }));
            expect(special.submit.preDispatch.call(element, makeEvent())).toBe(false);
            const completed = vi.fn();
            const job = jobs.shift()!().then(completed);
            await vi.waitFor(() => expect(editor.submittingForm).toBe(true));
            expect(completed).not.toHaveBeenCalled();
            expect(replayed).not.toHaveBeenCalled();
            rejectSave({ response: { status: 400, data: { message: 'Title is required.' } } });
            await job;
            expect(editor.submittingForm).toBe(false);
            expect(editor.listenForChanges).toHaveBeenCalledOnce();
            expect(element.inert).toBeFalsy();
            // A failed save releases the pending guard as well as the queue job.
            special.submit.preDispatch.call(element, makeEvent());
            expect(jobs).toHaveLength(1);
        });
    }
});
