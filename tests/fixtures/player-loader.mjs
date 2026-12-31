/**
 * Lets node import a player's source: adds ".js" to the imports webpack
 * resolves, and puts stand-ins where a real browser is needed.
 */
const STAND_INS = {
    '@wordpress/i18n': 'export const __ = (text) => text;',
    plyr: 'export default class Plyr { constructor(media){ this.media = media; this.on = () => {}; } once(){} play(){} destroy(){ this.destroyed = true; } }',
    './AtlasVoiceAnalytics': 'export default class { trackPlay(){} trackPause(){} trackEnd(){} trackProgress(){} setAudioDuration(){} }',
};

export async function resolve(specifier, context, next) {
    if (STAND_INS[specifier]) {
        return { url: 'data:text/javascript,' + encodeURIComponent(STAND_INS[specifier]), shortCircuit: true };
    }
    try {
        return await next(specifier, context);
    } catch (error) {
        if (specifier.startsWith('.')) {
            return next(specifier + '.js', context);
        }
        throw error;
    }
}
