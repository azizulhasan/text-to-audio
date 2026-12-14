/**
 * TTS-378: the local files a source file reaches through relative static
 * imports and re-exports (what webpack would put in its bundle from this repo).
 * Shared by the step 3 tests; not a test itself.
 */
import { existsSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

export const root = fileURLToPath(new URL('../..', import.meta.url));

const IMPORT = /(?:import|export)\s[^'"]*?from\s*['"](\.[^'"]+)['"]|import\s*['"](\.[^'"]+)['"]/g;

/** @returns {string[]} plugin-relative paths, forward slashes, the entry included. */
export function reach(entry) {
    const seen = new Set();
    const todo = [join(root, entry)];
    while (todo.length) {
        const file = todo.pop();
        if (seen.has(file)) continue;
        seen.add(file);
        for (const m of readFileSync(file, 'utf8').matchAll(IMPORT)) {
            const base = join(dirname(file), m[1] || m[2]);
            const hit = [base, base + '.js', join(base, 'index.js')].find((p) => existsSync(p) && statSync(p).isFile());
            if (hit) todo.push(hit);
        }
    }
    return [...seen].map((p) => relative(root, p).replace(/\\/g, '/'));
}
