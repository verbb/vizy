import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    TOOLBAR_STICKY_TOP_VAR,
    applyToolbarStickyTop,
    installToolbarStickyOffsetBridge,
    measureLivePreviewStickyTopPx,
    measureSlideoutScrollportStickyTopPx,
    measureSlideoutStickyTopPx,
} from '../../src/web/assets/field/src/ts/toolbar/toolbar-sticky-offset';

const originalGetComputedStyle = window.getComputedStyle.bind(window);

describe('toolbar sticky offset (Live Preview + slideout)', () => {
    afterEach(() => {
        document.body.replaceChildren();
        vi.restoreAllMocks();
    });

    it('measures LP sticky top as header height minus content padding', () => {
        const container = document.createElement('div');
        container.className = 'lp-editor-container';
        const header = document.createElement('header');
        header.className = 'lp-editor-header';
        Object.defineProperty(header, 'offsetHeight', { value: 44, configurable: true });
        const content = document.createElement('div');
        content.className = 'lp-content';
        container.append(header, content);
        document.body.append(container);

        // Craft LP: absolute header (~44) + padding-block-start (~68) on the
        // scrollport — sticky top:0 already sits at the padding edge.
        vi.spyOn(window, 'getComputedStyle').mockImplementation((el) => {
            if (el === content) {
                return { paddingBlockStart: '68px' } as CSSStyleDeclaration;
            }
            return originalGetComputedStyle(el);
        });

        // 44 - 68 = -24 pulls the strip flush under the absolute header.
        expect(measureLivePreviewStickyTopPx()).toBe(-24);
    });

    it('returns 0 when Live Preview UI is absent', () => {
        expect(measureLivePreviewStickyTopPx()).toBe(0);
    });

    it('pins padded slideout .so-body at -padding (pane header is a sibling)', () => {
        const slideout = document.createElement('div');
        slideout.className = 'slideout';
        const header = document.createElement('div');
        header.className = 'pane-header';
        const body = document.createElement('div');
        body.className = 'so-body';
        slideout.append(header, body);
        document.body.append(slideout);

        vi.spyOn(window, 'getComputedStyle').mockImplementation((el) => {
            if (el === body) {
                return { paddingBlockStart: '24px' } as CSSStyleDeclaration;
            }
            return originalGetComputedStyle(el);
        });

        expect(measureSlideoutScrollportStickyTopPx(body)).toBe(-24);
        expect(measureSlideoutStickyTopPx()).toBe(0);
    });

    it('pins sidebar .so-content at 0 when padding is 0', () => {
        const content = document.createElement('div');
        content.className = 'so-content';
        document.body.append(content);

        vi.spyOn(window, 'getComputedStyle').mockImplementation((el) => {
            if (el === content) {
                return { paddingBlockStart: '0px' } as CSSStyleDeclaration;
            }
            return originalGetComputedStyle(el);
        });

        expect(measureSlideoutScrollportStickyTopPx(content)).toBe(0);
    });

    it('returns null when no slideout scrollport is present', () => {
        expect(measureSlideoutStickyTopPx()).toBeNull();
    });

    it('writes negative and positive --vizy-toolbar-sticky-top values', () => {
        const content = document.createElement('div');
        applyToolbarStickyTop(content, 52);
        expect(content.style.getPropertyValue(TOOLBAR_STICKY_TOP_VAR)).toBe('52px');
        applyToolbarStickyTop(content, -24);
        expect(content.style.getPropertyValue(TOOLBAR_STICKY_TOP_VAR)).toBe('-24px');
        applyToolbarStickyTop(content, null);
        expect(content.style.getPropertyValue(TOOLBAR_STICKY_TOP_VAR)).toBe('');
    });
});

/** Records observers and lets a test deliver a resize notification on demand. */
class FakeResizeObserver {
    static instances: FakeResizeObserver[] = [];

    readonly observeCalls: Element[] = [];
    readonly observed = new Set<Element>();
    disconnected = false;

    constructor(private readonly callback: ResizeObserverCallback) {
        FakeResizeObserver.instances.push(this);
    }

    observe(target: Element): void {
        this.observeCalls.push(target);
        this.observed.add(target);
    }

    unobserve(target: Element): void {
        this.observed.delete(target);
    }

    disconnect(): void {
        this.disconnected = true;
        this.observed.clear();
    }

    deliver(): void {
        this.callback([], this as unknown as ResizeObserver);
    }
}

describe('installToolbarStickyOffsetBridge', () => {
    const paddingByElement = new Map<Element, string>();
    let disposeBridge: (() => void) | null = null;

    const pinOf = (el: HTMLElement): string => el.style.getPropertyValue(TOOLBAR_STICKY_TOP_VAR);

    const latestObserver = (): FakeResizeObserver => {
        const observer = FakeResizeObserver.instances.at(-1);
        if (!observer) throw new Error('No ResizeObserver was created');
        return observer;
    };

    const pinWrites = () => {
        const set = vi.spyOn(CSSStyleDeclaration.prototype, 'setProperty');
        const remove = vi.spyOn(CSSStyleDeclaration.prototype, 'removeProperty');
        return () => [...set.mock.calls, ...remove.mock.calls]
            .filter(([property]) => property === TOOLBAR_STICKY_TOP_VAR).length;
    };

    const hide = (el: HTMLElement) => vi.spyOn(el, 'getClientRects')
        .mockReturnValue([] as unknown as DOMRectList);

    const mountSlideout = (): { body: HTMLElement; header: HTMLElement } => {
        const container = document.createElement('div');
        container.className = 'slideout-container';
        const slideout = document.createElement('div');
        slideout.className = 'slideout';
        const header = document.createElement('div');
        header.className = 'pane-header';
        const body = document.createElement('div');
        body.className = 'so-body';
        slideout.append(header, body);
        container.append(slideout);
        document.body.append(container);
        paddingByElement.set(body, '24px');
        return { body, header };
    };

    const mountLivePreview = (headerHeight: number): { content: HTMLElement; header: HTMLElement } => {
        const container = document.createElement('div');
        container.className = 'lp-editor-container';
        const header = document.createElement('header');
        Object.defineProperty(header, 'offsetHeight', { value: headerHeight, configurable: true });
        const content = document.createElement('div');
        content.className = 'lp-content';
        container.append(header, content);
        document.body.append(container);
        paddingByElement.set(content, '68px');
        return { content, header };
    };

    beforeEach(() => {
        FakeResizeObserver.instances = [];
        vi.stubGlobal('ResizeObserver', FakeResizeObserver);
        // Hook Craft straight away so the bridge doesn't poll for Garnish.
        vi.stubGlobal('Garnish', { on: vi.fn() });
        vi.stubGlobal('Craft', { Preview: {}, Slideout: {} });
        vi.spyOn(window, 'getComputedStyle').mockImplementation((el) => {
            const padding = paddingByElement.get(el);
            if (padding !== undefined) {
                return { paddingBlockStart: padding } as CSSStyleDeclaration;
            }
            return originalGetComputedStyle(el);
        });
    });

    afterEach(() => {
        disposeBridge?.();
        disposeBridge = null;
        paddingByElement.clear();
        document.body.replaceChildren();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('keeps one observer and writes nothing when a resize leaves the pin unchanged', () => {
        const { body, header } = mountSlideout();
        disposeBridge = installToolbarStickyOffsetBridge();

        expect(pinOf(body)).toBe('-24px');
        expect(FakeResizeObserver.instances).toHaveLength(1);
        const observer = latestObserver();
        expect([...observer.observed]).toEqual([body, header]);

        const writes = pinWrites();
        const observeCalls = observer.observeCalls.length;
        // Each delivery used to tear the observer down and observe the same
        // elements again, which re-fired it on the next frame indefinitely.
        observer.deliver();
        observer.deliver();
        observer.deliver();

        expect(FakeResizeObserver.instances).toHaveLength(1);
        expect(observer.disconnected).toBe(false);
        expect(observer.observeCalls).toHaveLength(observeCalls);
        expect(writes()).toBe(0);
        expect(pinOf(body)).toBe('-24px');
    });

    it('drops the pin from a hidden shell and restores it when the shell is shown again', () => {
        const { body } = mountSlideout();
        disposeBridge = installToolbarStickyOffsetBridge();
        const observer = latestObserver();

        // Craft keeps a closed slideout in the DOM inside a `.hidden` container.
        const hidden = hide(body);
        observer.deliver();
        expect(pinOf(body)).toBe('');
        // Still observed, so reopening resizes it and resyncs the pin.
        expect(observer.observed.has(body)).toBe(true);

        const writes = pinWrites();
        observer.deliver();
        expect(writes()).toBe(0);

        hidden.mockRestore();
        observer.deliver();
        expect(pinOf(body)).toBe('-24px');
        expect(FakeResizeObserver.instances).toHaveLength(1);
    });

    it('updates the pin when a resize changes the measured offset', () => {
        const { content, header } = mountLivePreview(44);
        disposeBridge = installToolbarStickyOffsetBridge();
        const observer = latestObserver();
        expect(pinOf(content)).toBe('-24px');
        expect(observer.observed.has(header)).toBe(true);

        Object.defineProperty(header, 'offsetHeight', { value: 60, configurable: true });
        observer.deliver();
        expect(pinOf(content)).toBe('-8px');

        paddingByElement.set(content, '0px');
        observer.deliver();
        expect(pinOf(content)).toBe('60px');
        expect(FakeResizeObserver.instances).toHaveLength(1);
    });

    it('stops tracking a shell once it leaves the DOM and clears everything on dispose', () => {
        const { body } = mountSlideout();
        const lp = mountLivePreview(44);
        disposeBridge = installToolbarStickyOffsetBridge();
        const observer = latestObserver();

        body.closest('.slideout-container')?.remove();
        observer.deliver();
        expect(pinOf(body)).toBe('');
        expect(observer.observed.has(body)).toBe(false);
        expect(pinOf(lp.content)).toBe('-24px');

        disposeBridge();
        disposeBridge = null;
        expect(pinOf(lp.content)).toBe('');
        expect(observer.disconnected).toBe(true);
    });
});
