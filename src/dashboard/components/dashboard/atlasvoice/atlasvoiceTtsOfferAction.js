/**
 * TTS-266: what "Switch to AtlasVoice TTS" does for a site in this state.
 *
 * A site that is connected (also while it waits for email approval: the site
 * serves the browser voice until then) only needs its player switched. Every
 * other state, including a revoked key, needs the connect form first.
 *
 * @param {Object|null} state public_state() from tta/v1/atlasvoice_service.
 * @return {'switch'|'connect'}
 */
export function atlasVoiceTtsOfferAction(state) {
  return state && state.connected ? "switch" : "connect";
}
