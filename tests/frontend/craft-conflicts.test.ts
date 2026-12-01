import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { blockConflictedSubmit, isContentConflict, markConflict, observeSaveFailure, preventConflictedRequest, submitFullPage, unsavedContent } from '../../src/web/assets/field/src/ts/craft-conflicts';

const editors = new Map<string, any>();
const conflict = { response: { status: 409, data: { vizy: { conflict: { code: 'contentChanged' } } } } };
const event = () => ({ preventDefault: vi.fn(), stopImmediatePropagation: vi.fn() });
function form() {
    const form = document.createElement('form');
    form.id = `form-${Math.random()}`;
    form.innerHTML = '<input name="action" value="elements/save"><vizy-editor></vizy-editor>';
    form.querySelector('vizy-editor')!.id = `editor-${Math.random()}`;
    document.body.append(form);
    const editor = { isFullPage: true, settings: {}, enableAutosave: true, submittingForm: false,
        stopListeningForChanges: vi.fn(), listenForChanges: vi.fn(), trigger: vi.fn(),
        serializeForm: vi.fn(() => 'action=elements%2Fsave&title=Unsaved'), prepareData: (s: string) => s };
    editors.set(form.id, editor);
    // Happy DOM wraps createElement(form) in a named-property proxy; use the
    // same DOM identity returned by closest() in the request bridge.
    return { form: form.querySelector("vizy-editor")!.closest("form")!, editor };
}
beforeEach(() => {
    document.body.replaceChildren();
    window.Craft = { sendActionRequest: vi.fn().mockRejectedValue(conflict) };
    window.$ = ((form: HTMLFormElement) => ({ data: () => editors.get(form.id) })) as any;
});

describe('recoverable Craft conflicts', () => {
    it('recognizes only the structured conflict, not unrelated 409 errors', () => {
        expect(isContentConflict(conflict)).toBe(true);
        expect(isContentConflict({ response: { status: 409, data: { message: 'Changed' } } })).toBe(false);
        expect(isContentConflict({ response: { status: 500, data: conflict.response.data } })).toBe(false);
    });
    it('routes committed draft results from validation errors without pausing the form', () => {
        const { form: f, editor } = form();
        const other = form();
        Object.assign(editor, { draftElementIds: { 10: 20 }, draftElementUids: { original: 'existing-draft' } });
        const data = new URLSearchParams({ 'vizyTransport[test][editorId]': f.querySelector('vizy-editor')!.id }).toString();
        const response = { message: 'Heading cannot be blank.', draftElementIds: { 30: 40 }, draftElementUids: { neo: 'neo-draft' }, vizy: { results: [{ success: true, storageToken: 'committed-draft' }] } };
        const received = vi.fn();
        document.addEventListener('vizy:server-response', received);
        try {
            for (const status of [409, 500]) observeSaveFailure({ response: { status, data: response } }, data);
            observeSaveFailure({ response: { status: 400, data: { message: 'Rejected without persistence' } } }, data);
            expect(received).not.toHaveBeenCalled();
            observeSaveFailure({ response: { status: 400, data: response } }, data);
            expect(received).toHaveBeenCalledTimes(1);
            expect((received.mock.calls[0][0] as CustomEvent).detail).toBe(response);
            expect(editor.enableAutosave).toBe(true);
            expect((editor as any).draftElementIds).toEqual({ 10: 20, 30: 40 });
            expect((editor as any).draftElementUids).toEqual({ original: 'existing-draft', neo: 'neo-draft' });
            expect((other.editor as any).draftElementIds).toBeUndefined();
            expect(blockConflictedSubmit(f, event())).toBe(false);
        } finally {
            document.removeEventListener('vizy:server-response', received);
        }
    });
    it('pauses only the submitting form and blocks repeated Save and queued autosaves', () => {
        const a = form(); const b = form();
        const data = new URLSearchParams({ [`vizyTransport[abc][editorId]`]: a.form.querySelector('vizy-editor')!.id }).toString();
        observeSaveFailure(conflict, data);
        observeSaveFailure(conflict, data);
        expect(a.editor.enableAutosave).toBe(false);
        expect(b.editor.enableAutosave).toBe(true);
        expect(a.form.querySelectorAll('[data-vizy-save-notice]')).toHaveLength(1);
        expect(blockConflictedSubmit(a.form, event())).toBe(true);
        expect(blockConflictedSubmit(b.form, event())).toBe(false);
        expect(() => preventConflictedRequest(data)).toThrow();
        expect(() => preventConflictedRequest('title=Other')).not.toThrow();
    });
    it('retains the full form when a final save conflicts, without retrying the write', async () => {
        const { form: f, editor } = form();
        const ev = event();
        expect(submitFullPage(f, ev)).toBe(true);
        expect(submitFullPage(f, event())).toBe(true);
        await vi.waitFor(() => expect(f.hasAttribute('data-vizy-conflict')).toBe(true));
        expect(window.Craft!.sendActionRequest).toHaveBeenCalledTimes(1);
        expect(editor.submittingForm).toBe(false);
        expect(f.inert).toBeFalsy();
        expect(f.querySelector('vizy-editor')).not.toBeNull();
        expect(editor.listenForChanges).not.toHaveBeenCalled();
        expect(ev.preventDefault).toHaveBeenCalled();
    });
    it('keeps ordinary validation failures retryable and displays the field errors', async () => {
        window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: { status: 400, data: { errorSummary: ["Title cannot be blank."] } } });
        const { form: f, editor } = form();
        submitFullPage(f, event());
        await vi.waitFor(() => expect(editor.listenForChanges).toHaveBeenCalled());
        expect(f.textContent).toContain('Title cannot be blank.');
        expect(blockConflictedSubmit(f, event())).toBe(false);
        expect(editor.enableAutosave).toBe(true);
    });
    it('shows readable messages from Craft HTML summaries without inserting response markup', async () => {
        const summary = '<div class="error-summary" tabindex="-1"><div><h2>Found 2 errors</h2></div><ul class="errors"><li><a href="#" data-field-error-key="title"><em>Title</em> cannot be blank.</a></li><li><a href="#">Use &lt;draft&gt; &amp; review.<img src="invalid" onerror="alert(1)"></a></li></ul></div>';
        window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: { status: 400, data: { errorSummary: summary } } });
        const { form: f, editor } = form();
        submitFullPage(f, event());
        await vi.waitFor(() => expect(editor.listenForChanges).toHaveBeenCalled());
        const alert = f.querySelector('[data-vizy-save-notice]')!;
        expect(alert.textContent).toBe('Title cannot be blank. Use <draft> & review.');
        expect(alert.querySelector('a, img, em, .error-summary')).toBeNull();
        expect(f.inert).toBeFalsy();
        expect(blockConflictedSubmit(f, event())).toBe(false);
        submitFullPage(f, event());
        await vi.waitFor(() => expect(window.Craft!.sendActionRequest).toHaveBeenCalledTimes(2));
    });
    it('falls back to the response message for an empty HTML summary', async () => {
        window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: { status: 400, data: { errorSummary: '<div class="error-summary"><ul class="errors"></ul></div>', message: 'Entry could not be saved.' } } });
        const { form: f, editor } = form();
        submitFullPage(f, event());
        await vi.waitFor(() => expect(editor.listenForChanges).toHaveBeenCalled());
        expect(f.querySelector('[data-vizy-save-notice]')!.textContent).toBe('Entry could not be saved.');
    });
    it('exports current nested field values without signed transport or CSRF data', () => {
        const { form: f, editor } = form();
        editor.serializeForm.mockReturnValue(new URLSearchParams({
            title: 'Unsaved title', CRAFT_CSRF_TOKEN: 'secret',
            'fields[body]': JSON.stringify({ attrs: { _storageToken: 'signed' }, content: [{ attrs: { fieldSlots: { matrix: { entries: { new1: { fields: { label: 'Pending row', link: 'https://example.test' } } } } } } }] }),
            'vizyTransport[abc][editorContextToken]': 'signed-context',
        }).toString());
        markConflict(f);
        const exported = unsavedContent(f);
        expect(exported).toContain('Pending row');
        expect(exported).toContain('https://example.test');
        expect(exported).not.toContain('secret');
        expect(exported).not.toContain('signed');
    });
    it('uses the final Craft action override for Save as a new entry', async () => {
        const { form: f, editor } = form();
        editor.serializeForm.mockReturnValue('action=elements%2Fsave&action=elements%2Fduplicate&asUnpublishedDraft=true');
        submitFullPage(f, event());
        await vi.waitFor(() => expect(window.Craft!.sendActionRequest).toHaveBeenCalledWith('POST', 'elements/duplicate', expect.anything()));
    });
    it('pauses queued checks after a successful publication starts navigation', async () => {
        const { form: f, editor } = form();
        const queue = { pause: vi.fn() };
        Object.assign(editor, { queue });
        const navigate = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
        window.Craft!.sendActionRequest = vi.fn().mockResolvedValue({ data: { redirect: '/admin/entries' } });
        try {
            submitFullPage(f, event());
            await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/admin/entries'));
            expect(queue.pause).toHaveBeenCalledOnce();
            expect(editor.submittingForm).toBe(true);
            expect(f.inert).toBe(true);
            expect(editor.listenForChanges).not.toHaveBeenCalled();
        } finally {
            navigate.mockRestore();
        }
    });
    describe('successful saves', () => {
        let navigate: ReturnType<typeof vi.spyOn>;
        let displaySuccess: ReturnType<typeof vi.fn>;
        let postMessage: ReturnType<typeof vi.fn>;
        const element = { id: 10, canonicalId: 10, draftId: null };

        beforeEach(() => {
            navigate = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
            displaySuccess = vi.fn();
            postMessage = vi.fn();
            Object.assign(window.Craft!, { cp: { displaySuccess }, broadcaster: { postMessage } });
        });

        afterEach(() => {
            navigate.mockRestore();
        });

        it('treats Craft\'s Save and add another redirect as a successful save', async () => {
            const { form: f, editor } = form();
            const queue = { pause: vi.fn() };
            Object.assign(editor, { queue, settings: { draftId: 20, isProvisionalDraft: true } });
            editor.serializeForm.mockReturnValue('action=elements%2Fapply-draft&draftId=20&addAnother=1');
            // Craft answers an AJAX add-another with a 302 and X-Redirect, which axios rejects.
            window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: {
                status: 302,
                headers: { 'x-redirect': '/admin/entries/news/12?draftId=21&fresh=1' },
                data: { message: 'Entry saved.', modelName: 'element', element },
            } });

            submitFullPage(f, event());

            await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/admin/entries/news/12?draftId=21&fresh=1'));
            expect(f.querySelector('[data-vizy-save-notice]')).toBeNull();
            expect(displaySuccess).toHaveBeenCalledWith('Entry saved.', undefined);
            expect(queue.pause).toHaveBeenCalledOnce();
            expect(editor.listenForChanges).not.toHaveBeenCalled();
        });

        it('shows Craft\'s success notice and tells other tabs about the save', async () => {
            const { form: f, editor } = form();
            Object.assign(editor, { settings: { draftId: 20, isProvisionalDraft: true } });
            editor.serializeForm.mockReturnValue('action=elements%2Fapply-draft&draftId=20');
            const notificationSettings = { details: '<a class="chip">Entry</a>' };
            window.Craft!.sendActionRequest = vi.fn().mockResolvedValue({
                data: { message: 'Entry saved.', redirect: '/admin/entries', element, notificationSettings },
            });

            submitFullPage(f, event());

            await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/admin/entries'));
            expect(displaySuccess).toHaveBeenCalledWith('Entry saved.', notificationSettings);
            expect(postMessage.mock.calls.map(([message]) => message)).toEqual([
                { event: 'saveElement', id: 10 },
                { event: 'deleteDraft', canonicalId: 10, draftId: 20 },
            ]);
        });

        it.each([
            ['elements/save', {}, [{ event: 'saveElement', id: 10 }]],
            ['elements/apply-draft', { draftId: 10, isUnpublishedDraft: true }, [{ event: 'saveElement', id: 10 }]],
            ['elements/save-draft', { draftId: 20 }, []],
            ['elements/duplicate', {}, []],
        ])('sends the broadcasts Craft sends for %s', async (action, settings, expected) => {
            const { form: f, editor } = form();
            Object.assign(editor, { settings });
            editor.serializeForm.mockReturnValue(`action=${encodeURIComponent(action)}`);
            window.Craft!.sendActionRequest = vi.fn().mockResolvedValue({
                data: { message: 'Done.', redirect: '/admin/entries', element },
            });

            submitFullPage(f, event());

            await vi.waitFor(() => expect(navigate).toHaveBeenCalled());
            expect(postMessage.mock.calls.map(([message]) => message)).toEqual(expected);
            expect(displaySuccess).toHaveBeenCalledWith('Done.', undefined);
        });

        it.each([
            ['an SSO login redirect with no body', ''],
            ['an HTML page', '<html><body>Sign in</body></html>'],
            ['JSON without the saved element', { message: 'Please sign in.' }],
            ['an element without an ID', { modelName: 'element', element: {} }],
        ])('keeps the edits when a 302 with X-Redirect is %s', async (_label, data) => {
            const { form: f, editor } = form();
            window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: {
                status: 302,
                headers: { 'x-redirect': 'https://sso.example.com/login' },
                data,
            } });

            submitFullPage(f, event());

            await vi.waitFor(() => expect(editor.listenForChanges).toHaveBeenCalled());
            expect(f.querySelector('[data-vizy-save-notice]')).not.toBeNull();
            expect(f.inert).toBeFalsy();
            expect(navigate).not.toHaveBeenCalled();
            expect(displaySuccess).not.toHaveBeenCalled();
            expect(postMessage).not.toHaveBeenCalled();
        });

        it('keeps a redirect without X-Redirect, and conflicts, as failures', async () => {
            const { form: f, editor } = form();
            window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: { status: 302, headers: {}, data: { message: 'Moved.' } } });
            submitFullPage(f, event());
            await vi.waitFor(() => expect(editor.listenForChanges).toHaveBeenCalled());
            expect(f.querySelector('[data-vizy-save-notice]')!.textContent).toBe('Moved.');

            const other = form();
            window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ ...conflict, response: { ...conflict.response, headers: { 'x-redirect': '/admin/entries' } } });
            submitFullPage(other.form, event());
            await vi.waitFor(() => expect(other.form.hasAttribute('data-vizy-conflict')).toBe(true));

            expect(navigate).not.toHaveBeenCalled();
            expect(displaySuccess).not.toHaveBeenCalled();
            expect(postMessage).not.toHaveBeenCalled();
        });
    });
    it('removes Craft\'s add-another input when the save fails, so autosaves don\'t create entries', async () => {
        window.Craft!.sendActionRequest = vi.fn().mockRejectedValue({ response: { status: 400, data: { errorSummary: ['Title cannot be blank.'] } } });
        const { form: f, editor } = form();
        // Craft.submitForm() appends the alt action's params to the form before submitting.
        f.insertAdjacentHTML('beforeend', '<input type="hidden" name="addAnother" value="1"><input type="hidden" name="returnUrl" value="entries">');
        submitFullPage(f, event());
        await vi.waitFor(() => expect(editor.listenForChanges).toHaveBeenCalled());
        expect(f.textContent).toContain('Title cannot be blank.');
        expect(f.querySelector('input[name="addAnother"]')).toBeNull();
    });
    it('leaves slideout submission and non-save actions with Craft', () => {
        const { form: f, editor } = form();
        editor.isFullPage = false;
        expect(submitFullPage(f, event())).toBe(false);
        editor.isFullPage = true;
        f.querySelector('input')!.value = 'elements/delete';
        expect(submitFullPage(f, event())).toBe(false);
    });
});
