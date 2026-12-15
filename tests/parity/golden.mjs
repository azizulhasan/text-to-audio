/**
 * TTS-378 step 0: tiny helpers shared by the parity (golden-file) tests.
 *
 * A golden file holds what the code does today. A test compares the live
 * result with it; any difference is a behaviour change and turns the test red.
 *
 * To record a golden file again ON PURPOSE: PARITY_UPDATE=1 npm test
 * After step 0, only the TTS-347 lead changes the REST and boot golden files.
 */
import { readFileSync, writeFileSync, existsSync, mkdirSync } from 'node:fs';
import { dirname } from 'node:path';
import assert from 'node:assert/strict';

/** Compare `actual` with the JSON golden file at `path` (or write it in update mode). */
export function matchGolden(path, actual) {
    const json = JSON.stringify(actual, null, 2) + '\n';
    if (process.env.PARITY_UPDATE === '1' || !existsSync(path)) {
        if (process.env.CI && !existsSync(path)) {
            assert.fail(`golden file missing in CI: ${path}`);
        }
        mkdirSync(dirname(path), { recursive: true });
        writeFileSync(path, json);
        return;
    }
    assert.deepEqual(actual, JSON.parse(readFileSync(path, 'utf8')), `differs from the golden file ${path}`);
}

/**
 * Return the source of one top-level `function name(...) {...}` or
 * `const name = (...) => {...}` / `const name = {...}` from a file, so a pure
 * function can be tested without loading the file's browser-only imports.
 */
export function extractSource(file, name) {
    const src = readFileSync(file, 'utf8');
    const starts = [
        new RegExp(`(?:export\\s+)?function\\s+${name}\\s*\\(`),
        new RegExp(`(?:export\\s+)?const\\s+${name}\\s*=`),
    ];
    let at = -1;
    for (const re of starts) {
        const m = re.exec(src);
        if (m) {
            at = m.index;
            break;
        }
    }
    assert.ok(at >= 0, `${name} not found in ${file}`);
    // Walk to the first "{" of the body, then to its matching "}".
    // Strings and regexes in these functions hold no unbalanced braces.
    let i = src.indexOf('{', at + name.length);
    let depth = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') depth++;
        if (src[i] === '}') {
            depth--;
            if (depth === 0) break;
        }
    }
    return src.slice(at, i + 1).replace(/^export\s+/, '');
}
