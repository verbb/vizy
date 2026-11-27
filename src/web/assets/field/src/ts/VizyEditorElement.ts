import { Editor, getMarkRange, posToDOMRect } from '@tiptap/core';
import { BlockUiStateRegistry, FieldHostRegistry, type FieldHostRecord } from './registries';
import { FieldLayoutLoader } from './FieldLayoutLoader';
import { eagerFieldLayoutBlockUids } from './field-layout-mount-policy';
import { getFieldAdapter } from './transport/adapters';
import {
    adaptCanonicalForEditor,
    OPAQUE_CLIPBOARD_MIME,
    restoreCanonicalFromEditor,
} from './transport/opaque';
import { createEditorExtensions } from './editor-schema';
import { ACCEPTED_CANONICAL_TRANSACTION_META, reconcileDocument } from './reconcile-document';
import { createInsertionRegistry } from './insertion/registry';
import { registerLayoutInsertion } from './layout/insertion';
import { resolveLayoutPresets } from './layout/presets';
import type { InsertionRegistry } from './insertion/types';
import { InsertionOverlay } from './insertion/overlay';
import type { CanonicalNode, EditorBootstrap, EditorManifest, FinalizationResult, JsonValue } from './types';
import '@verbb/plugin-kit-web/components/button/pk-button.js';
import '@verbb/plugin-kit-web/components/alert';
import type { ToolbarUiActionDetail } from './toolbar/VizyToolbarElement';
import { refreshBlockSummaries } from './blocks/summary-sync';
import { selectLayoutTab } from './layout-tabs';
import {
    collapseEphemeralRootParagraph,
    ensureRootTypingSurface,
} from './typing-surface';
import type { VizyBlockElement } from './components/VizyBlockElement';
import { consumePendingBootstrap } from './bootstrap-queue';
import { VizyToolbarElement } from './toolbar/VizyToolbarElement';
import { VizyBubbleElement } from './toolbar/VizyBubbleElement';
import {
    activeLinkAttrs,
    VizyLinkBubbleElement,
} from './semantic/link-bubble';
import {
    isImageNodeSelected,
    VizyImageBubbleElement,
} from './semantic/image-bubble';
import {
    activeEmbedKind,
    VizyEmbedBubbleElement,
} from './semantic/embed-bubble';
import { hydrateImagePreviews } from './semantic/image-preview-cache';
import { setEditorLinkSettings } from './semantic/link-dialog';
import './semantic/image-dialog';
import './semantic/url-node-dialog';
import { NodeSelection, Selection } from '@tiptap/pm/state';
import { DOMParser as ProseMirrorDOMParser } from '@tiptap/pm/model';
import { refreshCraftSerializedVizyToken, rewriteCraftSerializedForm, submissionContentKey } from './serialize-form-capture';
import { registerVizyFormSerializer } from './craft-form-serializer';
import {
    EDITOR_FIELD_HAS_FOCUS_ATTR,
    installEditorSelectionGuard,
    resolveEditorBody,
} from './editor-field-focus';
import { playBlockInsertAnimation } from './blocks/block-insert-animation';
import { collectMountableBlockPrefetch, duplicateBlock } from './blocks/actions';
import { captureAnchoredMatrixSlots, readMatrixForCopy, type HostedAncestor } from './matrix-copy';
import { paintFieldBootFailure } from './field-boot-failure';
import { syncBlockStructuralActions, transactionChangesBlockStructure } from './extensions';
import { BLOCK_INSERT_KINDS } from './insertion/kinds';

type FinalizationStatus = FinalizationResult['finalizationStatus'];
export interface ServerDocumentResult extends FinalizationResult {
    requestKind: 'save' | 'autosave' | 'livePreview' | 'validation';
    submittedClientRevision: number;
    canonicalDocument: CanonicalNode;
    storageToken?: string;
    success: boolean;
}
type SubmissionMetadata = {
    editorId: string;
    fieldUid: string;
    editorContextToken: string;
    generation: number;
    clientRevision: number;
    requestKind: string;
};

function stable(value: unknown): string {
    return JSON.stringify(value, (_key, item) => {
        if (!item || typeof item !== 'object' || Array.isArray(item)) return item;
        return Object.fromEntries(Object.entries(item).sort(([a], [b]) => a.localeCompare(b)));
    });
}

/** How long to keep waiting for Craft's ElementEditor before giving up on the hook. */
const ELEMENT_EDITOR_TIMEOUT_MS = 10_000;

type SerializeFormHook = (event: { data: { serialized: string } }) => void;

/** The slice of `Craft.ElementEditor` this element touches. */
interface ElementEditorLike {
    on?: (name: string, callback: SerializeFormHook) => void;
    off?: (name: string, callback: SerializeFormHook) => void;
    serializeForm?: (removeActionParams?: boolean) => string;
    /** Craft's post-save baseline; null until something has actually been saved. */
    lastSerializedValue?: string | null;
}


export class VizyEditorElement extends HTMLElement {
    #bootstrap: EditorBootstrap | null = null;
    #editor: Editor | null = null;
    #mount: HTMLElement | null = null;
    #input: HTMLInputElement | null = null;
    #ui = new BlockUiStateRegistry();
    #hosts = new FieldHostRegistry();
    #loader: FieldLayoutLoader | null = null;
    #fieldLayoutPolicyDoc: object | null = null;
    #eagerFieldLayoutUids = new Set<string>();
    #insertion: InsertionRegistry | null = null;
    #insertionOverlay: InsertionOverlay | null = null;
    #toolbar: VizyToolbarElement | null = null;
    #bubble: VizyBubbleElement | null = null;
    #linkBubble: VizyLinkBubbleElement | null = null;
    #imageBubble: VizyImageBubbleElement | null = null;
    #embedBubble: VizyEmbedBubbleElement | null = null;
    #disposals: Array<() => void> = [];
    #revision = 0;
    #blockRevisions = new Map<string, number>();
    #writesEnabled = false;
    #contentTouched = false;
    #persistedBaselineCanonical = '';
    /** Last transport metadata minted, keyed by request kind + revision + content. */
    #lastSubmissionMetadata: { key: string; metadata: SubmissionMetadata } | null = null;
    #finalizationStatus: FinalizationStatus = 'complete';
    #finalizationErrors: readonly { code?: string; message?: string }[] = [];
    #retryToken: string | null = null;
    #finalizationDeferredReason: string | null = null;
    #finalizationVersion = 0;
    #uploadNotice: HTMLElementTagNameMap['pk-alert'] | null = null;
    #unsupportedNotice: HTMLElementTagNameMap['pk-alert'] | null = null;
    #clipboardNotice: HTMLElementTagNameMap['pk-alert'] | null = null;
    #captureNotice: HTMLElementTagNameMap['pk-alert'] | null = null;
    #characterCount: HTMLDivElement | null = null;
    #retryingUploads = false;
    #showUploadSuccess = false;
    #generation = 0;
    #submissions = new Map<number, { revision: number; canonical: string }>();
    #reconciling = false;
    #destroyed = false;
    #disconnectTimer: number | null = null;
    /** True while an insertion palette choice is executing — skips gutter/summary work. */
    #insertionSuspended = false;
    /** Retain the last caret while keyboard focus moves from ProseMirror into its toolbar. */
    #toolbarInsertionWarm = false;

    #usesRetainedToolbarSelection(): boolean {
        if (!this.#editor) return false;
        if (this.#editor.view.hasFocus()) return true;
        return this.#toolbarInsertionWarm && Boolean(this.#toolbar?.matches(':focus-within'));
    }

    /** Keep toolbar insertion affordances aligned with live maxBlocks policy. */
    #syncToolbarBlockAvailability(): void {
        if (!this.#toolbar || !this.#editor || !this.#bootstrap) return;
        if (!this.#insertion) {
            this.#toolbar.canAddBlock = this.#bootstrap.manifest.field.insertableBlockTypeUids.length > 0;
            return;
        }
        const position = this.#usesRetainedToolbarSelection()
            ? this.#editor.state.selection.from
            : 0;
        const context = this.#insertion.buildContext('inline', position);
        this.#toolbar.canAddBlock = context !== null
            && this.#insertion.query({ context, kinds: BLOCK_INSERT_KINDS, limit: 1 }).length > 0;
    }

    set bootstrap(value: EditorBootstrap) {
        if (this.#editor) throw new Error('editorAlreadyBootstrapped');
        this.#bootstrap = structuredClone(value);
        if (this.isConnected) queueMicrotask(() => this.#scheduleInitialize());
    }

    connectedCallback(): void {
        if (this.#disconnectTimer !== null) {
            window.clearTimeout(this.#disconnectTimer);
            this.#disconnectTimer = null;
        }
        queueMicrotask(() => this.#scheduleInitialize());
    }

    disconnectedCallback(): void {
        // Craft often detaches field markup briefly while wiring the Element Editor.
        // Defer teardown so a same-tick reconnect can still mount the editor.
        if (this.#disconnectTimer !== null) {
            window.clearTimeout(this.#disconnectTimer);
        }
        this.#disconnectTimer = window.setTimeout(() => {
            this.#disconnectTimer = null;
            if (!this.isConnected) {
                this.#teardown();
            }
        }, 0);
    }

    #scheduleInitialize(): void {
        if (!this.#bootstrap) {
            const embedded = this.#readEmbeddedBootstrap();
            if (embedded) {
                this.#bootstrap = structuredClone(embedded);
            } else if (this.id) {
                const pending = consumePendingBootstrap(this.id);
                if (pending) {
                    this.bootstrap = pending;
                    return;
                }
            }
        }
        // Hosted editors embed bootstrap in markup; missing it leaves an empty shell.
        if (!this.#bootstrap) {
            if (this.hasAttribute('data-vizy-hosted')) {
                this.#failBoot(new Error('hostedBootstrapMissing'));
            }
            return;
        }
        try {
            this.#initialize();
        } catch (error) {
            this.#failBoot(error);
        }
    }

    /** Hosted Vizy: bootstrap JSON shipped beside the hidden document input. */
    #readEmbeddedBootstrap(): EditorBootstrap | null {
        const node = this.querySelector(':scope > template[data-vizy-bootstrap]');
        // <template> content lives in .content; textContent on the host also works.
        const raw = (node instanceof HTMLTemplateElement
            ? node.content.textContent
            : node?.textContent)?.trim();
        if (!raw) return null;
        try {
            const parsed = JSON.parse(raw) as EditorBootstrap;
            node?.remove();
            return parsed;
        } catch {
            return null;
        }
    }

    /**
     * Surface a boot failure instead of leaving an empty field frame. Tears down
     * any partial UI, keeps the hidden document input, paints the alert.
     */
    #failBoot(error: unknown): void {
        console.error('[Vizy] Editor failed to initialize', error);
        try {
            this.#teardown();
        } catch {
            // Partial construction may leave teardown itself unhappy.
        }
        paintFieldBootFailure(this, error);
    }

    get editor(): Editor | null {
        return this.#editor;
    }

    get insertionRegistry(): InsertionRegistry | null {
        return this.#insertion;
    }

    get isDirty(): boolean {
        if (!this.#editor || !this.#contentTouched) return false;
        return stable(this.#canonicalProjection()) !== this.#persistedBaselineCanonical;
    }

    get fullySaved(): boolean {
        return !this.isDirty && this.#finalizationStatus === 'complete';
    }

    get finalizationState(): {
        status: FinalizationStatus;
        errors: readonly { code?: string; message?: string }[];
        retryToken: string | null;
    } {
        return {
            status: this.#finalizationStatus,
            errors: this.#finalizationErrors,
            retryToken: this.#retryToken,
        };
    }

    flush(_reason: 'submit' | 'autosave' | 'livePreview' | 'serialize' | 'validation'): string {
        // Hosted nested editors can be read by the parent adapter before TipTap
        // finishes booting — return the SSR/bootstrap hidden input, don't throw.
        if (!this.#editor || !this.#input) {
            if (this.#bootstrap?.hosted && this.#input?.value) {
                return this.#input.value;
            }
            throw new Error('editorNotReady');
        }
        this.#flushMountedFields();
        const canonical = this.#canonicalProjection();
        const encoded = this.#encodeSubmission(canonical);
        this.#input.value = encoded;
        return encoded;
    }

    acceptServerResult(result: ServerDocumentResult, generation: number): void {
        const submission = this.#submissions.get(generation);
        if (
            generation !== this.#generation
            || !submission
            || result.submittedClientRevision !== submission.revision
        ) return;
        if (result.requestKind === 'livePreview') return;
        if (!result.success) return;
        if (this.#bootstrap && result.storageToken) this.#bootstrap.storageToken = result.storageToken;
        this.#acceptFinalization(result);
        // The accepted server document is the content persistence fact. Reuse
        // UID-keyed hosts while adapting any normalization back into TipTap.
        if (result.submittedClientRevision === this.#revision) {
            this.#replaceWithServerCanonical(result.canonicalDocument);
            this.#acceptHostIdentities();
            // Baseline must use the same projection as isDirty/flush — raw
            // getJSON() / server envelopes can differ after restore+collapse.
            this.#persistedBaselineCanonical = stable(this.#canonicalProjection());
            this.#contentTouched = false;
            return;
        }
        // Pending/failed persistence advances the content baseline to prevent
        // autosave loops, but fullySaved remains false until the author catches up.
        this.#persistedBaselineCanonical = stable(this.#projectDocument(result.canonicalDocument));
        this.#contentTouched = stable(this.#canonicalProjection()) !== this.#persistedBaselineCanonical;
    }

    beginSubmission(): { generation: number; clientRevision: number } {
        const generation = ++this.#generation;
        this.#submissions.clear();
        this.#submissions.set(generation, {
            revision: this.#revision,
            canonical: stable(this.#canonicalProjection()),
        });
        return { generation, clientRevision: this.#revision };
    }

    destroy(): void {
        if (this.#destroyed) return;
        this.#destroyed = true;
        if (this.#disconnectTimer !== null) {
            window.clearTimeout(this.#disconnectTimer);
            this.#disconnectTimer = null;
        }
        this.#teardown();
    }

    #teardown(): void {
        this.#finalizationVersion++;
        this.#uploadNotice = null;
        this.#unsupportedNotice = null;
        this.#clipboardNotice = null;
        this.#captureNotice = null;
        this.#characterCount = null;
        this.#retryingUploads = false;
        this.#toolbarInsertionWarm = false;
        for (const dispose of this.#disposals.splice(0)) dispose();
        this.#hosts.destroy();
        this.#ui.clear();
        this.#insertion = null;
        this.#insertionOverlay?.destroy();
        this.#insertionOverlay = null;
        this.#editor?.destroy();
        this.#editor = null;
        this.#loader?.destroy();
        this.#loader = null;
        this.#fieldLayoutPolicyDoc = null;
        this.#eagerFieldLayoutUids.clear();
        this.#mount = null;
        this.#toolbar = null;
        this.#bubble = null;
        this.#linkBubble = null;
        this.#imageBubble = null;
        this.#embedBubble = null;
        this.querySelector('.vizy-editor-shell')?.remove();
    }

    #acceptFinalization(result: FinalizationResult): void {
        this.#showUploadSuccess = this.#finalizationStatus !== 'complete' && result.finalizationStatus === 'complete';
        this.#finalizationVersion++;
        this.#retryingUploads = false;
        this.#finalizationStatus = result.finalizationStatus;
        this.#finalizationErrors = result.finalizationErrors ?? [];
        this.#finalizationDeferredReason = result.finalizationDeferredReason ?? null;
        this.#retryToken = result.retryToken ?? null;
        if (this.#bootstrap) {
            this.#bootstrap.finalization = {
                finalizationStatus: this.#finalizationStatus,
                finalizationErrors: this.#finalizationErrors,
                finalizationDeferredReason: this.#finalizationDeferredReason,
                retryToken: this.#retryToken,
            };
        }
        this.#renderUploadStatus();
    }

    #renderUploadStatus(): void {
        const notice = this.#uploadNotice;
        if (!notice) return;
        notice.hidden = this.#finalizationStatus === 'complete' && !this.#showUploadSuccess;
        notice.variant = this.#finalizationStatus === 'complete'
            ? 'success'
            : this.#finalizationStatus === 'failed'
                ? 'error'
                : 'info';
        const t = (message: string) => window.Craft?.t?.('vizy', message) ?? message;
        const message = document.createElement('span');
        if (this.#finalizationStatus === 'complete') {
            message.textContent = t('Uploads completed.');
        } else if (this.#finalizationStatus === 'failed') {
            message.textContent = t('Some files could not be uploaded. Your content is saved. Retry the uploads or contact your administrator.');
        } else if (this.#finalizationDeferredReason === 'draftDeferredUntilCanonicalPublish') {
            message.textContent = t('Files will finish uploading when you publish this draft.');
        } else {
            message.textContent = t('Your content is saved, but file uploads are still pending.');
        }
        notice.replaceChildren(message);
        if (this.#retryToken && this.#finalizationStatus !== 'complete') {
            const button = document.createElement('pk-button');
            button.slot = 'actions';
            button.type = 'button';
            button.size = 'sm';
            button.textContent = t('Retry uploads');
            button.ariaLabel = t('Retry uploads');
            button.loading = this.#retryingUploads;
            button.disabled = this.#retryingUploads;
            button.addEventListener('click', () => { void this.#retryUploads(); });
            notice.append(button);
        }
    }

    async #retryUploads(): Promise<void> {
        const token = this.#retryToken;
        if (!token || this.#retryingUploads) return;
        const version = this.#finalizationVersion;
        this.#retryingUploads = true;
        this.#renderUploadStatus();
        try {
            const response = await window.Craft?.sendActionRequest?.<FinalizationResult & { success: boolean }>(
                'POST', 'vizy/finalization/retry', { data: { retryToken: token } },
            );
            if (!response?.data.success || !['complete', 'pending', 'failed'].includes(response.data.finalizationStatus)) {
                throw new Error('uploadRetryFailed');
            }
            if (version !== this.#finalizationVersion || this.#destroyed) return;
            // A retry acknowledges only the uploaded files. In particular, its
            // saved snapshot must never replace edits made since the owner save.
            this.#acceptFinalization(response.data);
        } catch {
            if (version !== this.#finalizationVersion || this.#destroyed) return;
            this.#retryingUploads = false;
            this.#finalizationStatus = 'failed';
            this.#renderUploadStatus();
        }
        this.#uploadNotice?.focus({ preventScroll: true });
    }

    /**
     * Requests one Block's FieldLayout. Failures are recorded on the host and
     * painted on the Block body — swallow the rejection so it is not an
     * unhandled promise, then re-sync so the alert is shown.
     */
    #mountFields(blockUid: string): void {
        const pending = this.#loader?.open(blockUid);
        // open() flips the host record to `loading` synchronously, so this first
        // sync is what puts the in-flight state on the Block header.
        this.#syncFieldLayoutState(blockUid);
        void pending
            ?.catch(() => this.#refreshSummaries())
            .finally(() => this.#syncFieldLayoutState(blockUid));
    }

    /** Author Retry — clear failed host state and request a fresh FieldLayout. */
    #retryFieldLayout(blockUid: string): void {
        const pending = this.#loader?.retry(blockUid);
        this.#syncFieldLayoutState(blockUid);
        void pending
            ?.catch(() => this.#refreshSummaries())
            .finally(() => this.#syncFieldLayoutState(blockUid));
    }

    /**
     * Cache by immutable ProseMirror document identity. NodeViews ask this while
     * they are being constructed, so recalculating by walking all Blocks for
     * every NodeView would turn a 500-Block load into quadratic work.
     */
    #eagerFieldLayouts(): ReadonlySet<string> {
        if (!this.#editor || !this.#bootstrap) return this.#eagerFieldLayoutUids;
        const doc = this.#editor.state.doc;
        if (this.#fieldLayoutPolicyDoc !== doc) {
            this.#fieldLayoutPolicyDoc = doc;
            this.#eagerFieldLayoutUids = new Set(
                eagerFieldLayoutBlockUids(doc, this.#bootstrap.manifest.blockTypes),
            );
        }
        return this.#eagerFieldLayoutUids;
    }

    /** Mount every mountable FieldLayout (batched). SSR covers Blocks already in the document. */
    #mountEagerFieldLayouts(): void {
        if (!this.#editor || !this.#bootstrap) return;
        const eagerUids = this.#eagerFieldLayouts();
        this.#editor.state.doc.descendants((node) => {
            if (node.type.name !== 'vizyBlock') return;
            const uid = String(node.attrs.blockUid);
            if (!eagerUids.has(uid)) return;
            const type = this.#bootstrap!.manifest.blockTypes[String(node.attrs.blockTypeUid)];
            if (!type?.fieldLayoutUid) return;
            this.#hosts.acquire(
                uid,
                String(node.attrs.blockTypeUid),
                type.fieldLayoutUid,
                type.fieldLayoutHash ?? null,
            );
            const status = this.#hosts.get(uid)?.status;
            if (status === 'mounted' || status === 'loading' || status === 'failed') return;
            this.#mountFields(uid);
        });
    }

    #applyFieldLayoutMountPolicy(): void {
        this.#mountEagerFieldLayouts();
    }

    /** Mirrors a host record's status onto its Block header. */
    #syncFieldLayoutState(blockUid: string): void {
        const record = this.#hosts.get(blockUid);
        const element = record?.root.closest<VizyBlockElement>('vizy-block');
        if (!element) return;
        const status = record?.status;
        element.fieldLayoutState = status === 'mounted'
            ? 'mounted'
            : status === 'loading'
                ? 'loading'
                : status === 'failed'
                    ? 'error'
                    : 'unmounted';
        element.fieldLayoutError = status === 'failed' ? (record?.errorMessage ?? null) : null;
        element.fieldLayoutErrorDetail = status === 'failed' ? (record?.errorDetail ?? null) : null;
        if (status === 'mounted' || status === 'failed') {
            element.fieldLayoutRetrying = false;
        }
    }

    /**
     * Starts a Block's FieldLayout mount immediately. Every mountable Block is
     * eager (see `field-layout-mount-policy.ts`); the loader coalesces bursts
     * into batched requests. Name kept for the NodeView service seam.
     *
     * Initial NodeViews often construct before the document baseline settles —
     * the policy pass at end of init starts those with the final revision.
     * Writes must already be enabled before open() or we no-op here.
     */
    #observeFieldViewport(element: HTMLElement): () => void {
        const uid = element.dataset.blockUid;
        let cancelled = false;
        if (uid && this.#writesEnabled) {
            // NodeViews are constructed before onTransaction advances Block
            // revisions. Hash and render after that update so an undo/remount
            // does not immediately invalidate its own FieldLayout response.
            queueMicrotask(() => {
                if (!cancelled && element.isConnected && this.#writesEnabled) this.#mountFields(uid);
            });
        }
        return () => { cancelled = true; };
    }

    #initialize(): void {
        if (!this.#bootstrap || this.#editor || this.#destroyed || !this.isConnected) return;
        this.querySelector('.vizy-editor-shell')?.remove();
        this.#input = this.querySelector<HTMLInputElement>('input[data-vizy-document]');
        if (!this.#input) throw new Error('canonicalInputMissing');
        const manifest = this.#bootstrap.manifest;
        this.#mount = document.createElement('div');
        this.#mount.className = 'vizy-editor-body';
        // One capture guard for the whole field: control presses never focus the
        // contenteditable mid-gesture (Chromium select-all). See editor-field-focus.ts.
        this.#disposals.push(installEditorSelectionGuard(this.#mount));
        this.#toolbar = document.createElement('vizy-toolbar');
        this.#toolbar.controls = manifest.toolbar?.controls ?? [];
        const insertableUids = manifest.field.insertableBlockTypeUids ?? [];
        this.#toolbar.canAddBlock = insertableUids.length > 0;
        // One insertable type → plain + (direct insert). Several → chevron + palette.
        this.#toolbar.addBlockNeedsMenu = insertableUids.length > 1;
        if (insertableUids.length === 1) {
            const sole = manifest.blockTypes[insertableUids[0]!];
            this.#toolbar.addBlockDirectLabel = sole?.name ? `Add ${sole.name}` : null;
        } else {
            this.#toolbar.addBlockDirectLabel = null;
        }
        this.#toolbar.linkAuthoring = {
            linkOptions: this.#bootstrap.linkOptions,
            elementSiteId: this.#bootstrap.elementSiteId,
            linkSelectorStorageKeyPrefix: `VizyInput.LinkTo.${manifest.field.fieldUid || 'field'}`,
        };
        this.#toolbar.imageAuthoring = {
            showUnpermittedFiles: this.#bootstrap.imageAuthoring?.showUnpermittedFiles ?? false,
            editorContextToken: this.#bootstrap.editorContextToken,
            volumes: this.#bootstrap.imageAuthoring?.volumes ?? [],
            transforms: this.#bootstrap.imageAuthoring?.transforms ?? [],
            defaultTransform: this.#bootstrap.imageAuthoring?.defaultTransform ?? '',
            defaultSource: this.#bootstrap.imageAuthoring?.defaultSource ?? null,
            elementSiteId: this.#bootstrap.elementSiteId,
            linkSelectorStorageKeyPrefix: `VizyInput.${manifest.field.fieldUid || 'field'}`,
        };
        // Same resolved presets slash/gutter Layout use — toolbar opens the chooser.
        this.#toolbar.layoutPresets = resolveLayoutPresets(manifest);
        this.#bubble = document.createElement('vizy-bubble');
        this.#bubble.controls = manifest.bubble?.enabled === false
            ? []
            : (manifest.bubble?.controls ?? []);
        // Link chip (URL · Edit · Unlink) — Formie/PK pattern; separate from formatting strip.
        this.#linkBubble = document.createElement('vizy-link-bubble');
        this.#imageBubble = document.createElement('vizy-image-bubble');
        this.#imageBubble.imageAuthoring = this.#toolbar.imageAuthoring;
        this.#embedBubble = document.createElement('vizy-embed-bubble');
        const surface = document.createElement('div');
        surface.className = 'vizy-editor-surface';
        // Field content follows Craft's site/translation orientation, independently
        // of the CP language used by the toolbar and other editor controls.
        if (this.#bootstrap.contentDirection) surface.dir = this.#bootstrap.contentDirection;
        const initialRows = manifest.field.initialRows;
        surface.style.setProperty('--vizy-initial-rows', String(
            typeof initialRows === 'number' && Number.isFinite(initialRows)
                ? Math.max(0, Math.floor(initialRows))
                : 7,
        ));
        this.#mount.append(this.#toolbar, surface);
        if (manifest.enabledExtensions?.includes('characterCount')) {
            this.#characterCount = document.createElement('div');
            this.#characterCount.className = 'vizy-character-count';
            this.#characterCount.setAttribute('role', 'status');
            this.#characterCount.setAttribute('aria-live', 'polite');
            this.#mount.append(this.#characterCount);
        }
        // Selection bubble portals via pk-popup on first sync — do not park it
        // under the editor body (that forced absolute coords + clipping).
        const shell = document.createElement('div');
        shell.className = 'vizy-editor-shell';
        this.#uploadNotice = document.createElement('pk-alert');
        this.#uploadNotice.className = 'vizy-upload-status';
        this.#uploadNotice.dataset.vizyUploadStatus = '';
        this.#uploadNotice.size = 'sm';
        this.#uploadNotice.announce = 'polite';
        this.#uploadNotice.tabIndex = -1;
        this.#unsupportedNotice = document.createElement('pk-alert');
        this.#unsupportedNotice.className = 'vizy-unsupported-status';
        this.#unsupportedNotice.dataset.vizyUnsupportedStatus = '';
        this.#unsupportedNotice.variant = 'warning';
        this.#unsupportedNotice.size = 'sm';
        this.#unsupportedNotice.announce = 'polite';
        this.#unsupportedNotice.heading = window.Craft?.t?.('vizy', 'Some content can’t be edited here.')
            ?? 'Some content can’t be edited here.';
        this.#unsupportedNotice.hidden = true;
        const unsupportedBody = document.createElement('span');
        unsupportedBody.textContent = window.Craft?.t?.(
            'vizy',
            'Vizy has preserved it and will keep it unchanged when you save.',
        ) ?? 'Vizy has preserved it and will keep it unchanged when you save.';
        this.#unsupportedNotice.append(unsupportedBody);
        this.#clipboardNotice = document.createElement('pk-alert');
        this.#clipboardNotice.className = 'vizy-clipboard-status';
        this.#clipboardNotice.dataset.vizyClipboardStatus = '';
        this.#clipboardNotice.variant = 'error';
        this.#clipboardNotice.size = 'sm';
        this.#clipboardNotice.announce = 'assertive';
        this.#clipboardNotice.hidden = true;
        this.#captureNotice = document.createElement('pk-alert');
        this.#captureNotice.className = 'vizy-capture-status';
        this.#captureNotice.dataset.vizyCaptureStatus = '';
        this.#captureNotice.variant = 'error';
        this.#captureNotice.size = 'sm';
        this.#captureNotice.announce = 'assertive';
        this.#captureNotice.hidden = true;
        shell.append(this.#uploadNotice, this.#unsupportedNotice, this.#clipboardNotice, this.#captureNotice, this.#mount);
        this.prepend(shell);
        const clearClipboardNotice = () => {
            if (!this.#clipboardNotice) return;
            this.#clipboardNotice.hidden = true;
            this.#clipboardNotice.textContent = '';
        };
        const onClipboardRejected = ((event: CustomEvent<{ code?: string; operation?: string }>) => {
            if (!this.#clipboardNotice) return;
            this.#clipboardNotice.variant = 'error';
            this.#clipboardNotice.announce = 'assertive';
            event.stopPropagation();
            const code = event.detail?.code ?? 'invalidPrivateSlice';
            const operation = event.detail?.operation ?? 'paste';
            const messages: Record<string, string> = {
                documentBytesExceeded: 'This Vizy content is too large to copy or paste safely. Split it into a smaller selection and try again.',
                nodeCountExceeded: 'This Vizy content contains too many nodes to copy or paste safely. Split it into a smaller selection and try again.',
                placeholderCountExceeded: 'This selection contains too many preserved items to copy or paste safely. Split it into a smaller selection and try again.',
                objectWidthExceeded: 'This Vizy content is too large to copy or paste safely. Split it into a smaller selection and try again.',
                placementAttemptsExceeded: 'This selection is too complex to copy or paste safely. Split it into a smaller selection and try again.',
                blockTypeNotInsertable: 'This content contains a Block type that is not available in this field.',
                fieldCaptureFailed: 'Vizy could not read every Block field, so the content was not copied or cut.',
                matrixFieldsNotLoaded: 'A Block’s fields haven’t loaded yet, so the content was not copied or cut. Try again once they’ve loaded.',
                matrixHiddenField: 'A Block has a hidden Matrix field with entries, so the content was not copied or cut. Show the field, then try again.',
                matrixHiddenHostedField: 'A Block has a hidden field with Blocks that have Matrix fields, so the content was not copied or cut. Show the field, then try again.',
                matrixNestedContent: 'A Block’s Matrix entries hold nested entries, or Blocks with Matrix fields of their own, so the content was not copied or cut.',
                matrixReadOnlyField: 'A Block has a Matrix field with entries you can’t edit, so the content was not copied or cut.',
                opaqueClipboardUnsupported: 'This preserved content cannot be copied or cut because this editor does not understand its original type. It will remain unchanged when you save.',
                policyRejected: 'This content cannot be inserted or removed because it would break this field’s Block limits.',
                invalidPrivateSlice: 'Vizy could not paste this content because its private clipboard data is invalid or incompatible.',
                wordRevisionsPlainText: 'Resolve tracked changes in Word before pasting into a plain-text field. Word’s plain text can include deleted revisions.',
            };
            if (operation === 'duplicate') {
                // A Duplicate always concerns one Block, and isn't a copy or cut.
                Object.assign(messages, {
                    fieldCaptureFailed: 'Vizy could not read every field of this Block, so it was not duplicated.',
                    matrixFieldsNotLoaded: 'This Block’s fields haven’t loaded yet, so it was not duplicated. Try again once they’ve loaded.',
                    matrixHiddenField: 'This Block has a hidden Matrix field with entries, so it was not duplicated. Show the field, then try again.',
                    matrixHiddenHostedField: 'This Block has a hidden field with Blocks that have Matrix fields, so it was not duplicated. Show the field, then try again.',
                    matrixNestedContent: 'This Block’s Matrix entries hold nested entries, or Blocks with Matrix fields of their own, so it was not duplicated.',
                    matrixReadOnlyField: 'This Block has a Matrix field with entries you can’t edit, so it was not duplicated.',
                });
            }
            const fallback = operation === 'paste'
                ? 'Vizy could not paste this content.'
                : `Vizy could not ${operation} this content.`;
            this.#clipboardNotice.textContent = window.Craft?.t?.('vizy', messages[code] ?? fallback)
                ?? messages[code]
                ?? fallback;
            this.#clipboardNotice.hidden = false;
        }) as EventListener;
        const onClipboardWarning = ((event: CustomEvent<{ codes?: string[] }>) => {
            if (!this.#clipboardNotice) return;
            const messages: Record<string, string> = {
                externalImagesOmitted: 'Images in this paste were omitted. Add them separately using an image-enabled field.',
                googleDocsSuggestions: 'This paste includes unresolved Google Docs suggestions. Resolve them in Google Docs before copying the final text.',
                googleDocsFootnotes: 'Google Docs footnotes were omitted from this paste. Add them separately.',
                wordCrossReferences: 'Word cross-references were pasted as static text. Check their wording and recreate any links in Vizy.',
                wordEquations: 'Word equations may be omitted or lose their structure in this paste. Check them against the source.',
            };
            const warnings = (event.detail?.codes ?? []).map((code) => messages[code]).filter(Boolean);
            if (!warnings.length) return;
            event.stopPropagation();
            this.#clipboardNotice.textContent = warnings.map((message) => window.Craft?.t?.('vizy', message) ?? message).join(' ');
            this.#clipboardNotice.variant = 'warning';
            this.#clipboardNotice.announce = 'polite';
            this.#clipboardNotice.hidden = false;
        }) as EventListener;
        this.addEventListener('copy', clearClipboardNotice, true);
        this.addEventListener('vizy-block-duplicated', clearClipboardNotice);
        this.addEventListener('cut', clearClipboardNotice, true);
        this.addEventListener('paste', clearClipboardNotice, true);
        this.addEventListener('vizy-clipboard-rejected', onClipboardRejected);
        this.addEventListener('vizy-clipboard-warning', onClipboardWarning);
        this.#disposals.push(() => {
            this.removeEventListener('copy', clearClipboardNotice, true);
            this.removeEventListener('vizy-block-duplicated', clearClipboardNotice);
            this.removeEventListener('cut', clearClipboardNotice, true);
            this.removeEventListener('paste', clearClipboardNotice, true);
            this.removeEventListener('vizy-clipboard-rejected', onClipboardRejected);
            this.removeEventListener('vizy-clipboard-warning', onClipboardWarning);
        });
        this.#acceptFinalization(this.#bootstrap.finalization ?? { finalizationStatus: 'complete' });
        let editor!: Editor;
        let insertion!: InsertionRegistry;
        const editorId = this.id || `vizy-editor-${manifest.field.fieldUid}`;
        const services = () => ({
            editor,
            manifest,
            ui: this.#ui,
            hosts: this.#hosts,
            insertion,
            // The loader already records the failure on the host record, which
            // the block header renders as an error state. Swallow the rejection
            // here so a rejected layout request doesn't also surface as an
            // unhandled promise error, and re-render so the state is shown.
            openFields: (uid: string) => this.#mountFields(uid),
            observeFieldViewport: (element: HTMLElement) => this.#observeFieldViewport(element),
            refreshSummaries: () => this.#refreshSummaries(),
            blockRevision: (uid: string) => this.#blockRevisions.get(uid) ?? 0,
            flushMountedFields: () => this.#flushMountedFields(),
            captureForCopy: <T>(input: T): T => this.#captureForCopy(input),
            prefetchPastedBlocks: (slice: unknown) => {
                const loader = this.#loader;
                if (!loader || !slice || typeof slice !== 'object') return undefined;
                const items = collectMountableBlockPrefetch(slice as Record<string, unknown>, { kind: 'root' }, manifest)
                    .map((item) => ({ ...item, documentRevision: this.#revision }));
                if (!items.length) return undefined;
                const discard = () => loader.discardPrefetchedBlocks(items.map((item) => item.blockUid));
                // A failed render still pastes. open() renders the fields after NodeView construction.
                return loader.prefetchNewBlocks(items).then(() => discard, () => discard);
            },
            duplicateBlock: async (uid: string) => {
                if (!this.#editor) return false;
                return duplicateBlock(this.#editor, uid, {
                    manifest,
                    documentRevision: () => this.#revision,
                    flushMountedFields: () => this.#flushMountedFields(),
                    captureForCopy: <T>(input: T): T => this.#captureForCopy(input),
                    prefetchNewBlocks: async (items) => {
                        if (!this.#loader) return;
                        await this.#loader.prefetchNewBlocks(items);
                    },
                    discardPrefetchedBlocks: (blockUids) => this.#loader?.discardPrefetchedBlocks(blockUids),
                    animateInsert: playBlockInsertAnimation,
                });
            },
            openAddBlockAbove: (blockUid: string, invoker: HTMLElement) => {
                this.#insertionOverlay?.openAddBlockAbove(blockUid, invoker);
            },
            suspendInsertionSideEffects: () => {
                this.#insertionSuspended = true;
            },
            resumeInsertionSideEffects: () => {
                this.#insertionSuspended = false;
                this.#toolbarInsertionWarm = false;
                this.#insertionOverlay?.sync();
                this.#refreshSummaries();
            },
            insertionSideEffectsSuspended: () => this.#insertionSuspended,
        });

        editor = new Editor({
            element: surface,
            extensions: createEditorExtensions(manifest, services),
            content: { type: 'doc', attrs: { schemaVersion: 2 }, content: [] },
            editorProps: {
                handleDOMEvents: {
                    paste(view, event) {
                        if (!manifest.field.pasteAsPlainText || !event.clipboardData) return false;
                        // Vizy private slices carry the only lossless copy of Blocks
                        // and preserved nodes. Let OpaqueClipboard consume those even
                        // when ordinary external paste is configured as plain text.
                        if (event.clipboardData.getData(OPAQUE_CLIPBOARD_MIME)) return false;
                        let text = event.clipboardData.getData('text/plain');
                        const html = event.clipboardData.getData('text/html');
                        if (!text && !html) return false;
                        if (!text) {
                            const body = new DOMParser().parseFromString(html, 'text/html').body;
                            const slice = ProseMirrorDOMParser.fromSchema(view.state.schema).parseSlice(body);
                            text = slice.content.textBetween(0, slice.content.size, '\n\n', '\n');
                        }
                        event.preventDefault();
                        // Use ProseMirror's plain-text path so paragraph breaks,
                        // current typing marks and paste/history hooks still apply.
                        view.pasteText(text, event);
                        return true;
                    },
                },
            },
            onTransaction: ({ transaction }) => {
                if (!transaction.docChanged) return;
                this.#syncCharacterCount();
                if (!this.#reconciling) this.#revision += 1;
                if (this.#writesEnabled) {
                    this.#contentTouched = true;
                    // TipTap-native edits (enabled, structure, …) do not touch named
                    // form controls, so Craft's FormObserver would never checkForm /
                    // create a provisional draft. Publish the hidden document + bubble
                    // change so ElementEditor sees the same dirty path as a normal field.
                    this.#publishDocumentToInput();
                }
                this.#updateBlockRevisions(transaction.before, transaction.doc);
                this.#reconcileLiveUids();
                this.#syncUnsupportedNotice();
                this.#syncToolbarBlockAvailability();
                if (transactionChangesBlockStructure(transaction)) {
                    syncBlockStructuralActions(editor, manifest, insertion);
                }
            },
        });
        this.#editor = editor;
        setEditorLinkSettings(editor, manifest.field.linkSettings, manifest.field.linkAttributes);
        if (this.#toolbar) this.#toolbar.editor = editor;
        if (this.#bubble) this.#bubble.editor = editor;
        if (this.#linkBubble) this.#linkBubble.editor = editor;
        if (this.#imageBubble) this.#imageBubble.editor = editor;
        if (this.#embedBubble) this.#embedBubble.editor = editor;
        // Block header tabs toggle Craft panes + Content Area slots for multi-tab layouts.
        const onLayoutTab = ((event: CustomEvent<{ index: number }>) => {
            const block = event.target;
            if (!(block instanceof HTMLElement) || block.localName !== 'vizy-block') return;
            const uid = block.getAttribute('data-block-uid');
            if (!uid) return;
            const record = this.#hosts.get(uid);
            if (!record || record.status !== 'mounted') return;
            selectLayoutTab(record, event.detail.index, block);
        }) as EventListener;
        this.addEventListener('vizy-layout-tab-change', onLayoutTab);
        this.#disposals.push(() => this.removeEventListener('vizy-layout-tab-change', onLayoutTab));

        // Block body Retry after FieldLayout failure — dedicated event so the
        // click path is not lost on the vizy-edit-fields target guard.
        const onRetryFieldLayout = ((event: Event) => {
            const detail = (event as CustomEvent<{ blockUid?: string }>).detail;
            const fromDetail = detail?.blockUid?.trim();
            const fromTarget = event.target instanceof HTMLElement
                ? event.target.getAttribute('data-block-uid')
                : null;
            const blockUid = fromDetail || fromTarget;
            if (!blockUid) return;
            event.stopPropagation();
            this.#retryFieldLayout(blockUid);
        }) as EventListener;
        this.addEventListener('vizy-retry-field-layout', onRetryFieldLayout);
        this.#disposals.push(() => this.removeEventListener('vizy-retry-field-layout', onRetryFieldLayout));

        insertion = createInsertionRegistry(
            {
                editor,
                manifest,
                documentRevision: () => this.#revision,
                createUid: () => crypto.randomUUID(),
                prefetchBlockFieldLayout: async (args) => {
                    if (!this.#loader) return;
                    await this.#loader.prefetchNewBlock({
                        ...args,
                        documentRevision: this.#revision,
                    });
                },
                discardPrefetchedBlock: (blockUid) => this.#loader?.discardPrefetchedBlocks([blockUid]),
                animateBlockInsert: (blockUid) => playBlockInsertAnimation(blockUid),
            },
            editorId,
            manifest.insertionItems ?? [],
        );
        this.#insertion = insertion;
        this.#disposals.push(registerLayoutInsertion(insertion, manifest));
        // Anchored to the writing surface, not the host: the overlay positions the
        // empty state and inline "+" buttons, which must line up with the prose
        // rather than the toolbar that also lives above it.
        this.#insertionOverlay = new InsertionOverlay(surface, services, {
            onToolbarAddBlockOpenChange: (open) => {
                if (this.#toolbar) this.#toolbar.addBlockOpen = open;
            },
        });
        const onToolbarUi = ((event: CustomEvent<ToolbarUiActionDetail>) => {
            const { action, invoker, hadEditorFocus } = event.detail ?? {};
            if (!invoker || !this.#insertionOverlay) return;
            if (action === 'insert-block') {
                const warm = Boolean(hadEditorFocus) || this.#usesRetainedToolbarSelection();
                this.#insertionOverlay.openToolbarInsert(invoker, {
                    hadEditorFocus: warm,
                    useCurrentSelection: warm,
                });
            }
        }) as EventListener;
        this.#toolbar?.addEventListener('vizy-toolbar-ui', onToolbarUi);
        this.#disposals.push(() => this.#toolbar?.removeEventListener('vizy-toolbar-ui', onToolbarUi));
        editor.on('selectionUpdate', () => {
            if (this.#insertionSuspended) return;
            this.#insertionOverlay?.sync();
            this.#syncToolbarBlockAvailability();
            this.#syncBubbles();
        });
        editor.on('focus', () => {
            this.#toolbarInsertionWarm = true;
            this.#syncToolbarBlockAvailability();
            // Refocusing an existing image selection need not change selection.
            if (isImageNodeSelected(editor)) this.#imageBubble?.syncToImage();
        });
        editor.on('blur', () => {
            // Chromium often blurs the CE on mouseup when selecting a non-editable
            // atom (image). Wait a frame — if focus returned (or our hold restored
            // it), keep the chips. Immediate hide was a visible flash with the
            // field ring.
            requestAnimationFrame(() => {
                if (!this.#editor || this.#editor.isDestroyed) return;
                try {
                    if (this.#editor.view.hasFocus()) return;
                } catch {
                    return;
                }
                // Atom select holds data-has-focus through the gesture. Hiding
                // here wiped the image/embed click anchor before re-sync, so the
                // chip opened at top-center instead of the pointer.
                const body = resolveEditorBody(this.#editor.view.dom);
                if (body?.hasAttribute(EDITOR_FIELD_HAS_FOCUS_ATTR)) return;
                if (!this.#toolbar?.matches(':focus-within')) {
                    this.#toolbarInsertionWarm = false;
                }
                this.#syncToolbarBlockAvailability();

                // Formatting strip was omitted here — click-off to Title kept it
                // visible while selectionUpdate (in-editor) correctly hid it.
                this.#bubble?.hide();
                this.#linkBubble?.hide();
                // Soft dismiss — keep click anchors for a same-gesture re-sync.
                this.#imageBubble?.hide();
                this.#embedBubble?.hide();
            });
        });
        // Defer overlay/summary work out of ProseMirror's dispatch stack. Running
        // nodeDOM/getBoundingClientRect synchronously during insert was freezing
        // long entries before the first transaction finished (tx stayed at 0).
        editor.on('transaction', ({ transaction }) => {
            if (!transaction.docChanged) return;
            queueMicrotask(() => {
                if (!this.#editor || this.#editor.isDestroyed) return;
                if (this.#insertionSuspended) return;
                this.#insertionOverlay?.sync();
                this.#refreshSummaries();
            });
        });
        this.#disposals.push(() => {
            this.#insertionOverlay?.destroy();
            this.#insertionOverlay = null;
            this.#toolbar?.remove();
            this.#toolbar = null;
            this.#bubble?.remove();
            this.#bubble = null;
            this.#linkBubble?.remove();
            this.#linkBubble = null;
            this.#imageBubble?.remove();
            this.#imageBubble = null;
            this.#embedBubble?.remove();
            this.#embedBubble = null;
        });
        this.#loader = new FieldLayoutLoader(
            this.#hosts,
            manifest,
            this.#bootstrap.editorContextToken,
            (uid) => this.#findBlock(uid),
            (record) => this.#bindHost(record),
        );
        // Preview URLs are session-only — hydrate before NodeViews paint.
        hydrateImagePreviews(this.#bootstrap.imagePreviews);
        this.#setAcceptedCanonical(this.#adaptForEditor(this.#bootstrap.document, manifest), true);
        this.#syncCharacterCount();
        this.#syncToolbarBlockAvailability();
        this.#syncUnsupportedNotice();
        this.#adoptInitialFieldLayouts();
        // Compare like with like: the baseline is the projection of what was just
        // loaded, not the raw bootstrap. Content Area materialization can legitimately
        // add empty areas to a Block whose stored content predates them, and that must
        // not read as an author edit and trigger an autosave.
        const loaded = stable(this.#canonicalProjection());
        this.#persistedBaselineCanonical = loaded;
        // Publish to the hidden input immediately rather than waiting for the first
        // capture hook to fire, so the input is correct for any serializer — including
        // Craft paths Vizy does not hook.
        this.#input.value = this.#encodeSubmission(this.#canonicalProjection());
        // Hosted nested editors do not own Craft ElementEditor — the outer Vizy does.
        if (!this.#bootstrap.hosted) {
            this.#registerCaptureHooks();
        }
        this.#writesEnabled = true;
        this.#reconcileLiveUids();
        this.#applyFieldLayoutMountPolicy();
        this.#refreshSummaries();
        this.#insertionOverlay?.sync();
    }

    #syncCharacterCount(): void {
        if (!this.#characterCount || !this.#editor || !this.#bootstrap) return;

        const storage = this.#editor.storage.characterCount as {
            characters?: () => number;
            words?: () => number;
        } | undefined;
        const characters = storage?.characters?.() ?? 0;
        const words = storage?.words?.() ?? 0;
        const limit = this.#bootstrap.manifest.extensionOptions?.characterCount?.limit ?? null;
        const characterLabel = limit === null
            ? (window.Craft?.t?.('vizy', 'Characters: {count}', { count: characters }) ?? `Characters: ${characters}`)
            : (window.Craft?.t?.('vizy', 'Characters: {count} / {limit}', { count: characters, limit })
                ?? `Characters: ${characters} / ${limit}`);
        const wordLabel = window.Craft?.t?.('vizy', 'Words: {count}', { count: words }) ?? `Words: ${words}`;

        this.#characterCount.textContent = `${characterLabel} · ${wordLabel}`;
        this.#characterCount.classList.toggle('is-over-limit', limit !== null && characters > limit);
    }

    /**
     * Initial forms are already rendered and carry their field-instance scripts.
     * Adopt synchronously before the browser can paint loading UI, while
     * writes are still disabled so Craft widget setup remains value-neutral.
     */
    #adoptInitialFieldLayouts(): void {
        if (!this.#bootstrap || !this.#loader) return;
        for (const response of this.#bootstrap.initialFieldLayouts ?? []) {
            if (response && typeof response === 'object' && 'ok' in response && response.ok === false) {
                const record = this.#loader.adoptInitialFailure(response);
                if (record) this.#syncFieldLayoutState(record.blockUid);
                continue;
            }
            const record = this.#loader.adoptInitial(response);
            if (record) this.#syncFieldLayoutState(record.blockUid);
        }
    }

    /**
     * Attaches the `serializeForm` hook to Craft's ElementEditor, waiting for the
     * instance if it does not exist yet.
     *
     * That hook is the only thing that keeps the `vizyHost[...]` inputs of a mounted
     * field layout out of the element's serialization, and adds Vizy's autosave
     * metadata. It lives on the ElementEditor instance rather than the form, so it can
     * only be attached once that instance exists — and which of the two initialises
     * first is genuinely undecided, since Vizy's own load is asynchronous.
     *
     * This used to be a single best-effort `$form.data('elementEditor')` read whose
     * result was optional-chained away. Losing that race left nothing stripping the
     * host inputs, so a field layout mounting mid-page added a parameter Craft had
     * never seen in its dirty baseline and Craft autosaved a provisional draft the
     * author never asked for — and every autosave silently lost its Vizy metadata.
     * Neither failure reported itself. Both orders are legitimate, so wait for the
     * instance rather than assuming it.
     */
    #attachElementEditor(
        form: HTMLFormElement,
        serialize: (event: { data: { serialized: string } }) => void,
        adoptBaseline: (serialized: string) => string,
        detachFormSerializer: () => void,
    ): void {
        let frame = 0;
        const deadline = performance.now() + ELEMENT_EDITOR_TIMEOUT_MS;
        let cancelled = false;
        this.#disposals.push(() => {
            cancelled = true;
            if (frame) cancelAnimationFrame(frame);
        });

        const attempt = () => {
            if (cancelled || this.#destroyed) return;
            const $form = window.$?.(form);
            const editor = $form?.data('elementEditor') as ElementEditorLike | undefined;
            if (!editor?.on) {
                // Craft's ElementEditor is constructed during CP init, which may be
                // after this element upgrades. Give it until the deadline, then stop:
                // a slideout or a bare form may legitimately never have one.
                if (performance.now() < deadline) frame = requestAnimationFrame(attempt);
                return;
            }

            detachFormSerializer();
            editor.on('serializeForm', serialize);
            this.#disposals.push(() => editor.off?.('serializeForm', serialize));
            const afterSave = () => {
                const token = this.#bootstrap?.storageToken;
                if (!token) return;
                // Craft adopts the submitted wire data after handling the response.
                // Only then advance acknowledged transport tokens in its snapshots.
                const initial = $form?.data('initialSerializedValue');
                if (typeof initial === 'string') {
                    $form?.data('initialSerializedValue', refreshCraftSerializedVizyToken(initial, this.id, token));
                }
                if (typeof editor.lastSerializedValue === 'string') {
                    editor.lastSerializedValue = refreshCraftSerializedVizyToken(editor.lastSerializedValue, this.id, token);
                }
            };
            editor.on('afterSaveDraft', afterSave);
            this.#disposals.push(() => editor.off?.('afterSaveDraft', afterSave));

            // A late hook adds Vizy's transport fields to the wire format. Adapt
            // only those fields in the existing snapshots: re-serializing the live
            // form here would swallow edits made while the runtime was loading.
            const initial = $form?.data('initialSerializedValue');
            if (typeof initial === 'string') {
                $form?.data('initialSerializedValue', adoptBaseline(initial));
            }
            if (typeof editor.lastSerializedValue === 'string') {
                editor.lastSerializedValue = adoptBaseline(editor.lastSerializedValue);
            }
        };
        attempt();
    }

    #refreshSummaries(): void {
        if (!this.#editor || !this.#bootstrap) return;
        refreshBlockSummaries(
            this.#editor,
            this.#bootstrap.manifest,
            this.#ui,
            this.#blockRevisions,
        );
    }

    /**
     * Image chip > embed chip (iframe/mediaEmbed) > link chip > formatting strip.
     * Never more than one at once.
     */
    #syncBubbles(): void {
        if (!this.#editor) return;
        const editor = this.#editor;

        if (isImageNodeSelected(editor) && this.#imageBubble && manifestHasImage(this.#bootstrap?.manifest)) {
            this.#bubble?.hide();
            this.#linkBubble?.hide();
            this.#embedBubble?.hide({ clearAnchor: true });
            this.#imageBubble.syncToImage();
            return;
        }

        this.#imageBubble?.hide({ clearAnchor: true });

        const embedKind = activeEmbedKind(editor);
        if (
            embedKind
            && this.#embedBubble
            && manifestHasNode(this.#bootstrap?.manifest, embedKind)
        ) {
            this.#bubble?.hide();
            this.#linkBubble?.hide();
            // Click-relative anchor lives on the bubble (same as image).
            this.#embedBubble.syncToEmbed(embedKind);
            return;
        }

        this.#embedBubble?.hide({ clearAnchor: true });

        const linkAttrs = activeLinkAttrs(editor);

        if (linkAttrs && this.#linkBubble && manifestHasLink(this.#bootstrap?.manifest)) {
            this.#bubble?.hide();
            const linkType = editor.state.schema.marks.link;
            const range = linkType
                ? getMarkRange(editor.state.selection.$from, linkType)
                : null;
            if (!range) {
                this.#linkBubble.hide();
                return;
            }
            this.#linkBubble.syncToLink({
                getClientRect: () => {
                    const liveType = editor.state.schema.marks.link;
                    const liveRange = liveType
                        ? getMarkRange(editor.state.selection.$from, liveType)
                        : null;
                    if (!liveRange) return new DOMRect();
                    return posToDOMRect(editor.view, liveRange.from, liveRange.to);
                },
                contextElement: editor.view.dom,
            }, linkAttrs);
            return;
        }

        this.#linkBubble?.hide();
        this.#syncFormattingBubble();
    }

    #syncFormattingBubble(): void {
        if (!this.#bubble || !this.#editor) return;
        const { selection } = this.#editor.state;
        if (selection.empty || selection instanceof NodeSelection) {
            this.#bubble.hide();
            return;
        }
        // Live rects for pk-popup autoUpdate — do not snapshot once. Floating UI
        // flip/shift keeps the strip in the viewport (Craft header / field edge).
        const editor = this.#editor;
        this.#bubble.syncToSelection({
            getClientRect: () => {
                const { selection: live } = editor.state;
                if (live.empty) return new DOMRect();
                return posToDOMRect(editor.view, live.from, live.to);
            },
            contextElement: editor.view.dom,
        });
    }

    #findBlock(uid: string): {
        node: import('@tiptap/pm/model').Node;
        revision: number;
        destination: { kind: 'root' };
    } | null {
        let found: import('@tiptap/pm/model').Node | null = null;
        let foundPos: number | null = null;
        this.#editor?.state.doc.descendants((node, pos) => {
            if (node.type.name === 'vizyBlock' && node.attrs.blockUid === uid) {
                found = node;
                foundPos = pos;
                return false;
            }
            return found === null;
        });
        if (!found || foundPos === null || !this.#editor) return null;
        return { node: found, revision: this.#blockRevisions.get(uid) ?? 0, destination: { kind: 'root' } };
    }

    #reconcileLiveUids(): void {
        queueMicrotask(() => {
            if (!this.#editor || this.#editor.isDestroyed) return;
            // A subsequent undo may already have restored a removed Block by
            // the time this runs. Dispose against the current document only.
            const live = new Set<string>();
            this.#editor.state.doc.descendants((node) => {
                if (node.type.name === 'vizyBlock') live.add(String(node.attrs.blockUid));
            });
            this.#hosts.reconcile(live);
            this.#ui.reconcile(live);
            this.#applyFieldLayoutMountPolicy();
        });
    }

    /**
     * A placement's wrapper may live in the Block's leading host or in any Content
     * Area's trailing fragment, so lookups have to span every host the Block owns.
     */
    #findWrapper(record: FieldHostRecord, wrapperId: string): HTMLElement | null {
        const selector = `#${CSS.escape(wrapperId)}`;
        for (const root of this.#hosts.roots(record.blockUid)) {
            const wrapper = root.querySelector<HTMLElement>(selector);
            if (wrapper) return wrapper;
        }
        return null;
    }

    #bindHost(record: FieldHostRecord): void {
        for (const dispose of record.disposals.splice(0)) dispose();
        record.capturedValues.clear();
        for (const metadata of record.response?.fields ?? []) {
            const wrapper = this.#findWrapper(record, metadata.wrapperId);
            if (!wrapper) continue;
            const adapter = getFieldAdapter(metadata.adapterId);
            // Snapshot what the server rendered, before anything can edit it, so the
            // flush can tell a real edit from the mere fact of having mounted.
            record.capturedValues.set(metadata.fieldLayoutElementUid, adapter.read(wrapper));
            record.disposals.push(adapter.bind(wrapper, () => {
                if (!this.#writesEnabled) return;
                // Craft widgets commonly emit both input and change for one
                // gesture. Do not create a second editor transaction after the
                // first callback has already captured the same value.
                if (stable(record.capturedValues.get(metadata.fieldLayoutElementUid))
                    === stable(adapter.read(wrapper))) {
                    return;
                }
                this.#contentTouched = true;
                this.#revision += 1;
                // The document must already contain live edits when copy,
                // delete, drag or dirty-state checks run before the next save.
                this.#flushMountedFields(record.blockUid);
                this.#publishDocumentToInput();
                this.#loader?.scheduleRefresh(record.blockUid);
            }));
        }
    }

    #flushMountedFields(onlyBlockUid?: string): void {
        if (!this.#editor) return;
        const writes = new Map<number, {
            fieldSlots: Record<string, JsonValue>;
            matrixAnchorUid: string | null;
        }>();
        const captures: Array<{ record: FieldHostRecord; uid: string; value: JsonValue }> = [];
        this.#editor.state.doc.descendants((node, pos) => {
            if (node.type.name !== 'vizyBlock') return;
            if (onlyBlockUid && node.attrs.blockUid !== onlyBlockUid) return;
            const record = this.#hosts.get(String(node.attrs.blockUid));
            if (record?.status !== 'mounted' || !record.response) return;
            // PHP can encode an empty slot map as []. Named properties assigned
            // to a JavaScript array disappear when the document is serialized.
            const slots = structuredClone({ ...(node.attrs.fieldSlots ?? {}) }) as Record<string, JsonValue>;
            let changed = false;
            let matrixAnchorUid = (node.attrs.matrixAnchorUid as string | null | undefined) ?? null;
            for (const metadata of record.response.fields) {
                const wrapper = this.#findWrapper(record, metadata.wrapperId);
                if (!wrapper) continue;
                const uid = metadata.fieldLayoutElementUid;
                const value = getFieldAdapter(metadata.adapterId).read(wrapper);
                const metaAnchor = metadata.matrixAnchorUid;
                if (typeof metaAnchor === 'string' && metaAnchor !== '' && metaAnchor !== matrixAnchorUid) {
                    matrixAnchorUid = metaAnchor;
                    changed = true;
                }
                // Mounting is value-neutral. After a save, unchanged controls may
                // also differ from PHP's canonical representation (e.g. string IDs).
                if (stable(record.capturedValues.get(uid)) === stable(value)) continue;
                captures.push({ record, uid, value });
                if (stable(slots[uid]) === stable(value)) continue;
                slots[uid] = value;
                changed = true;
            }
            if (changed) {
                writes.set(pos, { fieldSlots: slots, matrixAnchorUid });
            }
        });
        if (writes.size) {
            // Craft widgets own their input history. Capturing their current
            // values must not create a second, invisible TipTap undo operation.
            let transaction = this.#editor.state.tr.setMeta('addToHistory', false);
            for (const [pos, attrs] of writes) {
                const node = transaction.doc.nodeAt(pos);
                if (node) {
                    transaction = transaction
                        .setNodeAttribute(pos, 'fieldSlots', attrs.fieldSlots)
                        .setNodeAttribute(pos, 'matrixAnchorUid', attrs.matrixAnchorUid);
                }
            }
            this.#editor.view.dispatch(transaction);
        }
        // Advance only after every adapter read and document write succeeded.
        // Advancing each flush also preserves edits reverted to their mount value.
        for (const { record, uid, value } of captures) {
            record.capturedValues.set(uid, value);
        }
    }

    /**
     * A saved Block's Matrix rows live on its MatrixAnchor, and a copy can't keep
     * that anchor, so copies take untouched rows from the mounted widget instead.
     */
    #captureForCopy<T>(input: T): T {
        if (!this.#bootstrap) return input;
        return captureAnchoredMatrixSlots(
            input,
            this.#bootstrap.manifest.blockTypes,
            (blockUid, placementUid, context) => this.#readMatrixForCopy(blockUid, placementUid, context.ancestors, context.flushed),
        );
    }

    #readMatrixForCopy(
        blockUid: string,
        placementUid: string,
        ancestors: readonly HostedAncestor[],
        flushed: boolean,
    ): JsonValue | undefined {
        return readMatrixForCopy<VizyEditorElement>(this, {
            record: (editor, uid) => editor.#hosts.get(uid),
            wrapper: (editor, record, wrapperId) => editor.#findWrapper(record, wrapperId),
            // The first editor in a hosted placement's wrapper is that field's own.
            nestedEditor: (wrapper) => {
                const nested = wrapper.querySelector('vizy-editor');
                return nested instanceof VizyEditorElement ? nested : null;
            },
        }, blockUid, placementUid, ancestors, flushed);
    }

    #acceptHostIdentities(): void {
        this.#editor?.state.doc.descendants((node) => {
            if (node.type.name !== 'vizyBlock') return;
            const record = this.#hosts.get(String(node.attrs.blockUid));
            for (const metadata of record?.response?.fields ?? []) {
                if (metadata.adapterId !== 'craft.matrix') continue;
                // Draft creation may replace the Matrix anchor while keeping the
                // same mounted widgets. Future captures must use the accepted UID.
                metadata.matrixAnchorUid = node.attrs.matrixAnchorUid || undefined;
            }
        });
    }

    #canonicalProjection(): CanonicalNode {
        if (!this.#editor || !this.#bootstrap) throw new Error('editorNotReady');
        return this.#projectDocument(this.#editor.getJSON() as CanonicalNode);
    }

    #encodeSubmission(document: CanonicalNode): string {
        const token = this.#bootstrap?.storageToken;
        return stable(token ? { ...document, attrs: { ...document.attrs, _storageToken: token, _editorId: this.id } } : document);
    }

    /** Same restore+collapse pipeline used by flush / dirty — never compare raw TipTap JSON. */
    #projectDocument(document: CanonicalNode): CanonicalNode {
        if (!this.#bootstrap) throw new Error('editorNotReady');
        return collapseEphemeralRootParagraph(
            restoreCanonicalFromEditor(document),
            this.#bootstrap.manifest,
        );
    }

    /**
     * Write TipTap's current canonical JSON into the Craft hidden input and notify
     * ElementEditor. Does not flush mounted FieldLayout widgets — that stays on
     * serializeForm / submit (those widgets already fire their own input events).
     *
     * No ElementEditor pause. Craft FormObserver only reacts to named control
     * input/change (and a narrow MutationObserver filter); menu-driven TipTap
     * edits never hit that without this publish.
     */
    #publishDocumentToInput(): void {
        if (!this.#input || !this.#editor || !this.#writesEnabled) return;
        try {
            const encoded = this.#encodeSubmission(this.#canonicalProjection());
            if (this.#input.value === encoded) return;
            this.#input.value = encoded;
            this.#input.dispatchEvent(new Event('input', { bubbles: true }));
            this.#input.dispatchEvent(new Event('change', { bubbles: true }));
        } catch {
            // Mid-teardown / pre-boot projection can throw — skip the poke.
        }
    }

    /**
     * Canonical → editor document. Transport placeholders go in for anything this
     * Editor Config cannot represent, then the root typing surface is ensured.
     */
    #adaptForEditor(document: CanonicalNode, manifest: EditorManifest): CanonicalNode {
        if (!this.#editor) throw new Error('editorNotReady');
        return ensureRootTypingSurface(
            adaptCanonicalForEditor(document, this.#editor.schema, {
                nodes: [...manifest.enabledNodes, ...manifest.internalNodes],
                marks: manifest.enabledMarks,
            }),
            manifest,
        );
    }

    #replaceWithServerCanonical(document: CanonicalNode): void {
        if (!this.#editor || !this.#bootstrap) return;
        const adapted = this.#adaptForEditor(document, this.#bootstrap.manifest);
        if (stable(this.#editor.getJSON()) === stable(adapted)) return;
        this.#reconciling = true;
        try {
            this.#setAcceptedCanonical(adapted);
        } finally {
            this.#reconciling = false;
        }
    }

    #setAcceptedCanonical(adapted: CanonicalNode, initializing = false): void {
        if (!this.#editor) return;
        const parsed = this.#editor.schema.nodeFromJSON(adapted);
        const transaction = reconcileDocument(this.#editor.state.tr, parsed)
            .setMeta(ACCEPTED_CANONICAL_TRANSACTION_META, true)
            .setMeta('addToHistory', false);
        // The temporary empty document starts with AllSelection. Mapping it into
        // loaded content would make a cold toolbar insertion replace everything.
        // Only initialization resets it; acknowledgements preserve author selection.
        if (initializing) transaction.setSelection(Selection.atStart(transaction.doc));
        if (transaction.docChanged || transaction.selectionSet) this.#editor.view.dispatch(transaction);
    }

    /** Tell authors that opaque nodes are safe without exposing their raw payload. */
    #syncUnsupportedNotice(): void {
        if (!this.#unsupportedNotice || !this.#editor) return;
        let unsupported = false;
        this.#editor.state.doc.descendants((node) => {
            if (node.type.name !== 'unsupportedNode' && node.type.name !== 'unsupportedInlineNode') return;
            unsupported = true;
            return false;
        });
        this.#unsupportedNotice.hidden = !unsupported;
    }

    #updateBlockRevisions(
        before: import('@tiptap/pm/model').Node,
        after: import('@tiptap/pm/model').Node,
    ): void {
        const inventory = (doc: import('@tiptap/pm/model').Node): Map<string, string> => {
            const blocks = new Map<string, string>();
            doc.descendants((node) => {
                if (node.type.name === 'vizyBlock') {
                    blocks.set(String(node.attrs.blockUid), stable(node.toJSON()));
                }
            });
            return blocks;
        };
        const previous = inventory(before);
        const current = inventory(after);
        for (const [uid, hash] of current) {
            if (previous.get(uid) !== hash) {
                this.#blockRevisions.set(uid, (this.#blockRevisions.get(uid) ?? 0) + 1);
            }
        }
        for (const uid of this.#blockRevisions.keys()) {
            if (!current.has(uid)) this.#blockRevisions.delete(uid);
        }
    }

    #registerCaptureHooks(): void {
        const form = this.closest('form');
        if (!form || !this.#input) return;
        const fieldName = this.#input.name;
        const submit = (event: SubmitEvent) => {
            try {
                const metadata = this.#prepareSubmission('save', this.flush('submit'));
                this.#writeNativeMetadata(form, metadata);
                this.#clearCaptureFailure();
            } catch (error) {
                // Exceptions from DOM listeners do not cancel submission. Explicitly
                // stop the form so stale hidden JSON can never overwrite live fields.
                event.preventDefault();
                event.stopImmediatePropagation();
                this.#reportCaptureFailure(error);
            }
        };
        const formdata = (event: FormDataEvent) => {
            for (const key of [...event.formData.keys()]) {
                if (key.startsWith('vizyHost[') || key.includes('[vizyHost]')) event.formData.delete(key);
            }
            try {
                const canonical = this.flush('serialize');
                event.formData.delete(fieldName);
                event.formData.append(fieldName, canonical);
                this.#clearCaptureFailure();
            } catch (error) {
                // `formdata` is not cancellable. Removing the field is safer than
                // posting its stale hidden value; normal submit was already blocked.
                event.formData.delete(fieldName);
                this.#reportCaptureFailure(error);
            }
        };
        form.addEventListener('submit', submit, true);
        form.addEventListener('formdata', formdata);
        this.#disposals.push(() => form.removeEventListener('submit', submit, true));
        this.#disposals.push(() => form.removeEventListener('formdata', formdata));

        const serialize = (event: { data: { serialized: string } }) => {
            let canonical: string;
            try {
                canonical = this.flush('autosave');
                this.#clearCaptureFailure();
            } catch (error) {
                this.#reportCaptureFailure(error);
                throw error;
            }
            const metadata = this.#prepareSubmission('autosave', canonical);
            // Must stay on encodeURIComponent (%20), not URLSearchParams (`+`): Craft's
            // ElementEditor round-trips this string with decodeURIComponent, which leaves
            // `+` as a literal plus and corrupts spaces inside the JSON document.
            event.data.serialized = rewriteCraftSerializedForm(event.data.serialized, {
                fieldName,
                canonical,
                editorId: this.id,
                metadata: Object.fromEntries(
                    Object.entries(metadata).map(([key, value]) => [key, String(value)]),
                ),
            });
        };
        // Capture the loaded value before authors can interact with this editor.
        // Use it for baseline adoption even if ElementEditor itself attaches later.
        const initialCanonical = this.#input.value;
        const detachFormSerializer = registerVizyFormSerializer(form, {
            fieldName,
            initialCanonical,
            serialize: () => {
                try {
                    const canonical = this.flush('serialize');
                    this.#clearCaptureFailure();
                    return canonical;
                } catch (error) {
                    this.#reportCaptureFailure(error);
                    throw error;
                }
            },
        });
        this.#disposals.push(detachFormSerializer);
        const initialMetadata = this.#prepareSubmission('autosave', initialCanonical);
        this.#attachElementEditor(form, serialize, (serialized) => rewriteCraftSerializedForm(serialized, {
            fieldName,
            canonical: initialCanonical,
            editorId: this.id,
            metadata: Object.fromEntries(
                Object.entries(initialMetadata).map(([key, value]) => [key, String(value)]),
            ),
        }), detachFormSerializer);

        const response = (event: Event) => {
            const payload = (event as CustomEvent<unknown>).detail;
            if (!payload || typeof payload !== 'object') return;
            const results = (payload as { vizy?: { results?: unknown[] } }).vizy?.results;
            if (!Array.isArray(results)) return;
            for (const item of results) {
                if (
                    item
                    && typeof item === 'object'
                    && (item as { editorId?: string }).editorId === this.id
                ) {
                    const generation = Number((item as { generation?: number }).generation);
                    this.acceptServerResult(item as ServerDocumentResult, generation);
                }
            }
        };
        document.addEventListener('vizy:server-response', response);
        this.#disposals.push(() => document.removeEventListener('vizy:server-response', response));
    }

    #reportCaptureFailure(error: unknown): void {
        if (!this.#captureNotice) return;
        const message = 'Vizy could not read every Block field, so this entry was not saved. Check the Block errors and try again.';
        this.#captureNotice.textContent = window.Craft?.t?.('vizy', message) ?? message;
        this.#captureNotice.hidden = false;
        this.#captureNotice.focus({ preventScroll: true });
        console.error('[Vizy] Submission cancelled because Block fields could not be captured', error);
    }

    #clearCaptureFailure(): void {
        if (!this.#captureNotice) return;
        this.#captureNotice.hidden = true;
        this.#captureNotice.textContent = '';
    }

    /**
     * Mints the transport metadata for one submission, reusing the previous mint when
     * nothing has changed.
     *
     * Craft decides whether to autosave by string-comparing successive
     * `serializeForm()` results, and it posts the very string it compared. So
     * serializing has to be idempotent for unchanged content. Minting a fresh
     * generation per call made every serialization differ from the one before it, which
     * left the form permanently dirty: Craft autosaved a provisional draft moments after
     * page load, and again on every subsequent check, without the author touching
     * anything.
     *
     * Distinct content mints a new generation. Revision counters can also advance
     * for an edit immediately reverted before serialization, so they are not part
     * of the state key. An actual `save` always mints fresh: it is an event.
     */
    #prepareSubmission(
        requestKind: 'save' | 'autosave' | 'livePreview' | 'validation',
        canonical?: string,
    ): SubmissionMetadata {
        if (!this.#bootstrap) throw new Error('editorNotReady');
        const key = `${requestKind}:${submissionContentKey(canonical ?? stable(this.#canonicalProjection()))}`;
        if (requestKind !== 'save' && this.#lastSubmissionMetadata?.key === key) {
            return this.#lastSubmissionMetadata.metadata;
        }
        const submission = this.beginSubmission();
        const metadata: SubmissionMetadata = {
            editorId: this.id,
            fieldUid: this.#bootstrap.manifest.field.fieldUid,
            editorContextToken: this.#bootstrap.editorContextToken,
            generation: submission.generation,
            clientRevision: submission.clientRevision,
            requestKind,
        };
        this.#lastSubmissionMetadata = { key, metadata };
        return metadata;
    }

    #writeNativeMetadata(
        form: HTMLFormElement,
        metadata: SubmissionMetadata,
    ): void {
        form.querySelectorAll(`[data-vizy-transport="${CSS.escape(this.id)}"]`).forEach((input) => input.remove());
        const prefix = `vizyTransport[${this.id}]`;
        for (const [key, value] of Object.entries(metadata)) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = `${prefix}[${key}]`;
            input.value = String(value);
            input.dataset.vizyTransport = this.id;
            form.append(input);
        }
    }
}

function manifestHasLink(manifest: EditorManifest | undefined): boolean {
    return Boolean(manifest?.enabledMarks?.includes('link'));
}

function manifestHasImage(manifest: EditorManifest | undefined): boolean {
    return Boolean(manifest?.enabledNodes?.includes('image'));
}

function manifestHasNode(manifest: EditorManifest | undefined, name: string): boolean {
    return Boolean(manifest?.enabledNodes?.includes(name));
}

customElements.define('vizy-editor', VizyEditorElement);

declare global {
    interface HTMLElementTagNameMap {
        'vizy-editor': VizyEditorElement;
    }
}
