import { createHash, randomBytes } from 'node:crypto';
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { sha256Hex } from '../../src/web/assets/field/src/ts/sha256';

describe('SHA-256 fallback for plain-HTTP control panels', () => {
    // Lengths around the 55/56 and 64-byte padding boundaries, plus multi-block input.
    it.each([0, 1, 3, 55, 56, 57, 63, 64, 65, 119, 120, 127, 128, 1000, 70_000])(
        'matches SHA-256 for %i bytes',
        (length) => {
            const bytes = new Uint8Array(randomBytes(length));
            expect(sha256Hex(bytes)).toBe(createHash('sha256').update(bytes).digest('hex'));
        },
    );

    it('matches the published test vectors', () => {
        const encode = (text: string) => new TextEncoder().encode(text);
        expect(sha256Hex(encode(''))).toBe('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
        expect(sha256Hex(encode('abc'))).toBe('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
        expect(sha256Hex(encode('abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq')))
            .toBe('248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1');
    });

    it('hashes multi-byte UTF-8 the same as the server', () => {
        const text = '{"heading":"Ünïcödé 日本語 🎉","n":[1,2.5,null]}';
        const bytes = new TextEncoder().encode(text);
        expect(sha256Hex(bytes)).toBe(createHash('sha256').update(text, 'utf8').digest('hex'));
    });
});

it('does not call secure-context-only crypto APIs outside their fallbacks', () => {
    // `crypto.randomUUID` and `crypto.subtle` are missing on plain-HTTP origins. UUIDs go
    // through `createUuid()` and Block hashes through `hashFieldLayoutBlock()`.
    const allowed: Record<string, RegExp[]> = {
        'shared/uuid.ts': [/crypto\.randomUUID/],
        'field/src/ts/semantic/footnotes.ts': [/crypto\.randomUUID/],
        'field/src/ts/FieldLayoutLoader.ts': [/crypto\.subtle/],
    };
    const root = resolve(process.cwd(), 'src/web/assets');
    const offenders: string[] = [];
    const walk = (dir: string): void => {
        for (const entry of readdirSync(dir, { withFileTypes: true })) {
            const path = join(dir, entry.name);
            if (entry.isDirectory()) {
                if (entry.name !== 'dist' && entry.name !== 'node_modules') walk(path);
                continue;
            }
            if (!/\.(ts|js)$/.test(entry.name)) continue;
            const file = relative(root, path);
            readFileSync(path, 'utf8').split('\n').forEach((line, index) => {
                if (/^\s*(\*|\/\/|\/\*)/.test(line) || !/crypto\.(randomUUID|subtle)/.test(line)) return;
                if ((allowed[file] ?? []).some((pattern) => pattern.test(line))) return;
                offenders.push(`${file}:${index + 1}: ${line.trim()}`);
            });
        }
    };
    walk(root);
    expect(offenders).toEqual([]);
});
