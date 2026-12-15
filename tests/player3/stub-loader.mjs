/**
 * TTS-378: a Node module hook for the player 3 tests.
 *
 * - The player imports Plyr (an npm package that needs a real DOM) and the
 *   listen analytics (which load the speech library); generate() uses
 *   neither and the tests never draw a player, so both resolve to empty classes.
 * - The plugin's sources import like webpack does, without ".js" and with
 *   folders for their index.js; Node needs the file.
 * Every other import is the real file.
 */
import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export async function resolve(specifier, context, next) {
    if (specifier === 'plyr') {
        return { url: 'data:text/javascript,export default class Plyr { constructor() {} destroy() {} }', shortCircuit: true };
    }
    if (/\/AtlasVoiceAnalytics(\.js)?$/.test(specifier)) {
        return { url: 'data:text/javascript,export default class AtlasVoiceAnalytics {}', shortCircuit: true };
    }
    if (/^\.\.?\//.test(specifier) && !/\.[cm]?js$/.test(specifier)) {
        const asFile = new URL(specifier + '.js', context.parentURL);
        const asFolder = new URL(specifier.replace(/\/?$/, '/') + 'index.js', context.parentURL);
        return next(existsSync(fileURLToPath(asFile)) ? asFile.href : asFolder.href, context);
    }
    return next(specifier, context);
}
