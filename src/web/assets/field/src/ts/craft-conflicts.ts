import '@verbb/plugin-kit-web/components/alert';
import '@verbb/plugin-kit-web/components/button/pk-button.js';
import { pauseMatrixObservers } from './craft-matrix-observers';

export interface CraftSubmitEvent {
    customTrigger?: { data(name: string): unknown };
    saveShortcut?: boolean;
    autosave?: boolean;
    preventDefault(): void;
    stopImmediatePropagation(): void;
}

interface Editor {
    queue?: { pause(): void };
    isFullPage?: boolean;
    enableAutosave?: boolean;
    submittingForm?: boolean;
    draftElementIds?: Record<string, number>;
    draftElementUids?: Record<string, string>;
    settings: { draftId?: number; isUnpublishedDraft?: boolean; isProvisionalDraft?: boolean };
    serializeForm(removeActionParams: boolean): string;
    prepareData(data: string): string;
    stopListeningForChanges(): void;
    listenForChanges(): void;
    trigger(event: string): void;
}
type SaveResponse = {
    data: { redirect?: string; message?: string; notificationSettings?: Record<string, unknown>; element?: { id?: number } };
    headers?: Record<string, string>;
};
type CraftNotices = {
    cp?: { displaySuccess?(message: string, settings?: Record<string, unknown>): void };
    broadcaster?: { postMessage(message: unknown): void };
};
interface UnloadForms { not(form: HTMLFormElement): UnloadForms }
function allowNavigation(form: HTMLFormElement): void {
    const cp = (window.Craft as typeof window.Craft & { cp?: { $confirmUnloadForms?: UnloadForms } })?.cp;
    if (cp?.$confirmUnloadForms) cp.$confirmUnloadForms = cp.$confirmUnloadForms.not(form);
}
type Failure = { response?: { status?: number; headers?: Record<string, string>; data?: { message?: string; errorSummary?: unknown; draftElementIds?: Record<string, number>; draftElementUids?: Record<string, string>; vizy?: { results?: unknown[]; conflict?: { code?: string; reviewUrl?: string | null } } } } };
const conflicts = new WeakSet<HTMLFormElement>();
const saving = new WeakSet<HTMLFormElement>();
const pendingSaves = new WeakMap<HTMLFormElement, Promise<void>>();
const saveActions = new Set(['elements/save', 'elements/save-draft', 'elements/apply-draft', 'elements/duplicate']);
const t = (message: string) => window.Craft?.t?.('vizy', message) ?? message;
const editorFor = (form: HTMLFormElement) => (window.$?.(form).data('elementEditor') as Editor | undefined);
const stop = (event: CraftSubmitEvent) => { event.preventDefault(); event.stopImmediatePropagation(); };

/** The Craft action a submit will run. */
export function submitAction(form: HTMLFormElement, event: CraftSubmitEvent): string | null {
    const customAction = typeof event.customTrigger?.data === 'function'
        ? event.customTrigger.data('action')
        : undefined;
    // Craft.submitForm() appends action overrides, so the final input wins as it
    // does in the request payload.
    const actionInputs = form.querySelectorAll<HTMLInputElement>('input[name="action"]');
    const action = customAction ?? actionInputs.item(actionInputs.length - 1)?.value;
    return typeof action === 'string' ? action : null;
}

/** Resolve only actions that publish content through Vizy's guarded save path. */
export function saveAction(form: HTMLFormElement, event: CraftSubmitEvent): string | null {
    const action = submitAction(form, event);
    return action !== null && saveActions.has(action) ? action : null;
}

function notice(form: HTMLFormElement, heading: string, message: string) {
    let alert = form.querySelector<HTMLElementTagNameMap['pk-alert']>(':scope > [data-vizy-save-notice]');
    if (!alert) {
        alert = document.createElement('pk-alert');
        alert.dataset.vizySaveNotice = '';
        alert.variant = 'error';
        alert.announce = 'assertive';
        alert.tabIndex = -1;
        form.prepend(alert);
    }
    alert.heading = t(heading);
    alert.replaceChildren(document.createTextNode(t(message)));
    return alert;
}

/** A reference copy of current form values, not a claim of a restorable Craft draft. */
export function unsavedContent(form: HTMLFormElement): string {
    const serialized = editorFor(form)?.serializeForm(false);
    if (serialized === undefined) throw new Error('The editor is no longer available.');
    const fields: Array<{ name: string; value: unknown }> = [];
    for (const [name, raw] of new URLSearchParams(serialized)) {
        if (!/^(fields(?:\[|$)|title$|slug$|siteId$|elementId$|draftId$)/.test(name)) continue;
        let value: unknown = raw;
        try {
            value = JSON.parse(raw);
            // Signed transport belongs to this open editor, not the exported content.
            value = JSON.parse(JSON.stringify(value, (key, item) =>
                ['_storageToken', '_editorContextToken', '_editorId'].includes(key) ? undefined : item));
        } catch { /* Plain field values remain strings. */ }
        fields.push({ name, value });
    }
    return JSON.stringify({ format: 'vizy-unsaved-content', version: 1, fields }, null, 2);
}

export function markConflict(form: HTMLFormElement, reviewUrl?: string | null): void {
    if (conflicts.has(form)) return;
    conflicts.add(form);
    form.dataset.vizyConflict = '';
    const editor = editorFor(form);
    if (editor) {
        editor.enableAutosave = false;
        editor.stopListeningForChanges();
    }
    const alert = notice(form, 'This content changed elsewhere', 'Your changes have not been saved. Keep this editor open while you review the latest version. Download your unsaved content before reloading; the download is a reference copy, not an importable draft.');
    const actions = document.createElement('div');
    actions.slot = 'actions';
    const latest = document.createElement('pk-button');
    latest.textContent = t('View latest saved version');
    // A separate window preserves this form, including nested field widgets.
    latest.addEventListener('click', () => window.open(reviewUrl || window.location.href, '_blank', 'noopener,noreferrer'));
    const download = document.createElement('pk-button');
    download.textContent = t('Download unsaved content');
    download.addEventListener('click', () => {
        try {
            const url = URL.createObjectURL(new Blob([unsavedContent(form)], { type: 'application/json' }));
            const link = document.createElement('a');
            link.href = url;
            link.download = 'vizy-unsaved-content.json';
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch {
            const message = document.createElement('p');
            message.textContent = t('The download could not be created. Keep this editor open and copy your changes before reloading.');
            alert.append(message);
        }
    });
    const reload = document.createElement('pk-button');
    reload.textContent = t('Discard changes and reload');
    reload.addEventListener('click', () => {
        if (window.confirm(t('Discard the unsaved changes in this editor and reload the saved version?'))) {
            delete form.dataset.vizyConflict;
            allowNavigation(form);
            window.location.reload();
        }
    });
    actions.append(latest, download, reload);
    alert.append(actions);
}

export function isContentConflict(error: unknown): error is Failure {
    const response = (error as Failure | null)?.response;
    return response?.status === 409 && response.data?.vizy?.conflict?.code === 'contentChanged';
}

function requestForms(data: unknown): Set<HTMLFormElement> {
    const forms = new Set<HTMLFormElement>();
    if (typeof data !== 'string') return forms;
    for (const [name, id] of new URLSearchParams(data)) {
        if (!/^vizyTransport\[[^\]]+\]\[editorId\]$/.test(name)) continue;
        const field = document.getElementById(id);
        const form = field?.matches('vizy-editor') ? field.closest('form') : null;
        if (form) forms.add(form);
    }
    return forms;
}

export function observeSaveFailure(error: unknown, data: unknown): void {
    if (isContentConflict(error)) requestForms(data).forEach((form) => markConflict(form, (error as Failure).response?.data?.vizy?.conflict?.reviewUrl));
    const response = (error as Failure | null)?.response;
    // A rejected publish can still have committed the draft. Route only the
    // server's explicit persisted results through the normal generation guard,
    // while leaving the request rejected so Craft keeps its validation errors.
    if (response?.status === 400 && Array.isArray(response.data?.vizy?.results)) {
        requestForms(data).forEach((form) => {
            const editor = editorFor(form);
            if (!editor) return;
            // Native Matrix/Neo controls resolve copied draft identities through
            // Craft's editor, even when publication keeps this form open.
            editor.draftElementIds = { ...editor.draftElementIds, ...response.data?.draftElementIds };
            editor.draftElementUids = { ...editor.draftElementUids, ...response.data?.draftElementUids };
        });
        document.dispatchEvent(new CustomEvent('vizy:server-response', { detail: response.data }));
    }
}

export function preventConflictedRequest(data: unknown): void {
    if ([...requestForms(data)].some((form) => conflicts.has(form))) {
        // Queued checks and Live Preview must not keep sending the rejected version.
        throw { response: { status: 409, data: { message: t('This content changed elsewhere. Your changes have not been saved.'), vizy: { conflict: { code: 'contentChanged' } } } } };
    }
}

export function blockConflictedSubmit(form: HTMLFormElement, event: CraftSubmitEvent): boolean {
    if (!conflicts.has(form)) return false;
    stop(event);
    form.querySelector<HTMLElement>('[data-vizy-save-notice]')?.focus();
    return true;
}

/** Use Craft's serializer, actions and redirects while retaining the live form on failure. */
export function submitFullPage(form: HTMLFormElement, event: CraftSubmitEvent): boolean {
    const editor = editorFor(form);
    if (!editor?.isFullPage || !window.Craft?.sendActionRequest) return false;
    const action = saveAction(form, event);
    if (!action) return false;
    // Craft treats an ordinary Save on a named draft as autosave, without navigation.
    if (editor.settings.draftId && !editor.settings.isUnpublishedDraft && !editor.settings.isProvisionalDraft
        && event.autosave !== false && editor.enableAutosave
        && (event.saveShortcut || event.customTrigger?.data('action') === 'elements/save-draft')) return false;
    stop(event);
    if (saving.has(form)) return true;
    saving.add(form);
    const operation = save(form, editor, action);
    pendingSaves.set(form, operation);
    void operation.finally(() => pendingSaves.delete(form));
    return true;
}

/** Keep Craft's queue job alive while a recoverable full-page save is pending. */
export function pendingFullPageSave(form: HTMLFormElement): Promise<void> | undefined {
    return pendingSaves.get(form);
}

async function save(form: HTMLFormElement, editor: Editor, action: string): Promise<void> {
    const wasInert = form.inert;
    editor.submittingForm = true;
    editor.stopListeningForChanges();
    const resumeMatrixObservers = pauseMatrixObservers(form);
    let navigated = false;
    try {
        editor.trigger('beforeSubmit');
        const data = editor.prepareData(editor.serializeForm(false));
        // As with a native navigation, don't accept edits after capturing the save.
        form.inert = true;
        // Craft appends action overrides from the clicked menu item. Like PHP,
        // use the last value rather than the original hidden form action.
        const saveAction = new URLSearchParams(data).getAll('action').at(-1) ?? action;
        const response = await window.Craft!.sendActionRequest!('POST', saveAction, {
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, data,
        }).catch((error: unknown) => {
            // Craft answers an AJAX "Save and add another" with a 302 and an X-Redirect
            // header to the new entry. Axios rejects it, but the save succeeded. Only trust
            // it when it has the saved element Craft's success response always includes, so
            // another redirect, such as a sign-in page, still keeps the edits on the page.
            const redirected = (error as Failure | null)?.response;
            if (redirected?.status && redirected.status >= 300 && redirected.status < 400
                && redirected.headers?.['x-redirect'] && isSavedElementResponse(redirected.data)) {
                return redirected as SaveResponse;
            }
            throw error;
        }) as SaveResponse;
        const redirect = response.headers?.['x-redirect'] ?? response.data?.redirect;
        if (!redirect) throw new Error('The save response did not include a destination. Check the saved version before retrying.');
        announceSave(editor, saveAction, data, response.data);
        // Craft's normal full-page submission removes its unload guard too.
        allowNavigation(form);
        window.location.assign(redirect);
        // Navigation is asynchronous. Pending form checks must not start in the
        // gap after publication, when this editor still has submittingForm set.
        editor.queue?.pause();
        navigated = true;
    } catch (error) {
        if (!form.isConnected) return;
        if (isContentConflict(error)) {
            markConflict(form, error.response?.data?.vizy?.conflict?.reviewUrl);
        } else {
            const failure = (error as Failure)?.response?.data;
            const messages: string[] = [];
            const collect = (value: unknown): void => {
                if (typeof value === 'string') {
                    // Craft returns a rendered error summary on full-page saves.
                    // Parse it inertly and keep only message text; response markup
                    // must never become live DOM inside the notice.
                    const template = document.createElement('template');
                    template.innerHTML = value;
                    const summary = template.content.querySelector('.error-summary');
                    if (summary) {
                        summary.querySelectorAll('script, style, template').forEach((node) => node.remove());
                        summary.querySelectorAll('ul.errors > li').forEach((item) => {
                            const message = item.textContent?.trim();
                            if (message) messages.push(message);
                        });
                    } else {
                        messages.push(value);
                    }
                }
                else if (value && typeof value === 'object') Object.values(value).forEach(collect);
            };
            collect(failure?.errorSummary);
            notice(form, 'Changes could not be saved', messages.join(' ') || failure?.message
                || (error instanceof Error ? error.message : 'Your changes remain in this editor. Check your connection and try saving again.'));
        }
    } finally {
        saving.delete(form);
        if (!navigated) {
            // Craft.submitForm() appended the alt action's params. Left in place after a
            // failed Save and add another, every later autosave would create another entry.
            form.querySelectorAll(':scope > input[name="addAnother"]').forEach((input) => input.remove());
            form.inert = wasInert;
            editor.submittingForm = false;
            editor.trigger('afterSubmit');
            if (!conflicts.has(form)) {
                editor.listenForChanges();
                resumeMatrixObservers();
            }
            form.querySelector<HTMLElement>('[data-vizy-save-notice]')?.focus();
        }
    }
}

/** Craft's `ElementsController::_asSuccess()` always sends the saved element. */
function isSavedElementResponse(data: unknown): boolean {
    const result = data as { modelName?: unknown; element?: { id?: unknown } } | null | undefined;
    return result?.modelName === 'element' && typeof result.element?.id === 'number';
}

/**
 * Craft only sets its success notice and tells other tabs about a save when the request
 * doesn't accept JSON, so send what Craft would have for this AJAX save.
 */
function announceSave(editor: Editor, action: string, data: string, result: SaveResponse['data']): void {
    const craft = window.Craft as (typeof window.Craft & CraftNotices) | undefined;
    try {
        const id = result?.element?.id;
        if (typeof id === 'number' && (action === 'elements/save' || action === 'elements/apply-draft')) {
            craft?.broadcaster?.postMessage({ event: 'saveElement', id });
            // Applying a draft deletes it, unless it was an unpublished draft that became the entry.
            const draftId = editor.settings.draftId ?? Number(new URLSearchParams(data).get('draftId'));
            if (action === 'elements/apply-draft' && !editor.settings.isUnpublishedDraft && draftId) {
                craft?.broadcaster?.postMessage({ event: 'deleteDraft', canonicalId: id, draftId });
            }
        }
        // The page navigates straight after, so the notice shows while the next page loads.
        if (result?.message) craft?.cp?.displaySuccess?.(result.message, result.notificationSettings);
    } catch {
        // A notice or broadcast must never stop the saved page from navigating.
    }
}

window.addEventListener('beforeunload', (event) => {
    if (document.querySelector('form[data-vizy-conflict]')) {
        event.preventDefault();
        event.returnValue = '';
    }
});
