import { vi } from 'vitest';

/**
 * Stubs `crypto` as a browser exposes it on a plain-HTTP origin that isn't localhost:
 * `getRandomValues` only, with no `randomUUID` or `subtle`. Undo with `vi.unstubAllGlobals()`.
 */
export function stubInsecureContextCrypto(): void {
    const webCrypto = globalThis.crypto;
    vi.stubGlobal('crypto', {
        getRandomValues: (array: Parameters<Crypto['getRandomValues']>[0]) => webCrypto.getRandomValues(array),
    });
}

export const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
