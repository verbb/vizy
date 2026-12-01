import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createHash } from 'node:crypto';
import fixtures from '../Fixtures/block-hashes.json';
import { FieldLayoutLoader, hashFieldLayoutBlock } from '../../src/web/assets/field/src/ts/FieldLayoutLoader';
import { FieldHostRegistry } from '../../src/web/assets/field/src/ts/registries';
import type { EditorManifest } from '../../src/web/assets/field/src/ts/types';
import { UUID_V4, stubInsecureContextCrypto } from './support/insecure-crypto';

it.each(fixtures)('hashes $name against independently specified canonical JSON', async (fixture) => {
    expect(createHash('sha256').update(fixture.canonicalJson).digest('hex')).toBe(fixture.sha256);
    expect(await hashFieldLayoutBlock(fixture.block)).toBe(fixture.sha256);
});

describe('on a plain-HTTP CP without SubtleCrypto or crypto.randomUUID', () => {
    beforeEach(() => {
        stubInsecureContextCrypto();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it.each(fixtures)('hashes $name to the same SHA-256', async (fixture) => {
        expect(await hashFieldLayoutBlock(fixture.block)).toBe(fixture.sha256);
    });

    it('requests a new Block\'s fields with its hash and a request ID', async () => {
        const fixture = fixtures[0];
        const sendActionRequest = vi.fn(async (_method: string, _action: string, options: { data: unknown }) => {
            const { items } = options.data as { items: Array<{ requestId: string }> };
            return { data: { results: items.map(({ requestId }) => ({ requestId, ok: false, error: 'stop' })) } };
        });
        vi.stubGlobal('Craft', { sendActionRequest });
        const loader = new FieldLayoutLoader(
            new FieldHostRegistry(),
            { blockTypes: { 'type-a': { fieldLayoutUid: 'layout-a' } } } as unknown as EditorManifest,
            'context',
            () => null,
            () => {},
        );

        await expect(loader.prefetchNewBlock({
            blockUid: 'block-a',
            blockTypeUid: 'type-a',
            block: fixture.block as Record<string, unknown>,
            destination: { kind: 'root' },
            documentRevision: 1,
        })).rejects.toMatchObject({ code: 'stop' });

        const [item] = (sendActionRequest.mock.calls[0][2].data as { items: Array<{ requestId: string; blockHash: string }> }).items;
        expect(item.blockHash).toBe(fixture.sha256);
        expect(item.requestId).toMatch(UUID_V4);
        loader.destroy();
    });
});
