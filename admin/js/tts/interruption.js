/**
 * TTS-410: notice when something else stops our browser speech.
 *
 * Chrome has ONE speech engine for every tab. When another tab (another post with
 * a player, a read-aloud extension) speaks, Chrome cuts our sentence with the
 * error "interrupted" (Safari and Firefox say "canceled"). The player never knew,
 * so the button kept saying "Pause" and reading never came back until the visitor
 * pressed Pause, then Play. No DOM access here, so the rule is unit-tested
 * (tests/speech-interruption.test.mjs).
 */

const CUT_ERRORS = ['interrupted', 'canceled'];

/**
 * True when a speech error means "someone else stopped us", so the player should
 * offer Resume from the cut sentence.
 *
 * Errors we cause ourselves are ignored: our Pause (the button is then already
 * "resume"), and a new play, which cancels the previous reading (its sentences
 * belong to an older speak call).
 *
 * @param {Object} event       The utterance's error event (event.error is the reason).
 * @param {number} speakCall   Number of the speak call the utterance belongs to.
 * @param {number} currentCall Number of the latest speak call.
 * @param {string} listenStatus The player's state: 'pause' means it is reading.
 * @returns {boolean}
 */
export function isCutByOthers(event, speakCall, currentCall, listenStatus) {
    const reason = event && event.error;

    return CUT_ERRORS.includes(reason)
        && speakCall === currentCall
        && listenStatus === 'pause';
}

/**
 * True for the errors that only mean "this sentence was cut". The speak promise
 * must not fail on them: when Chrome goes on with our next sentence by itself,
 * the reading still has to end normally (button back to "Listen").
 *
 * @param {Object} event The utterance's error event.
 * @returns {boolean}
 */
export function isCutError(event) {
    return CUT_ERRORS.includes(event && event.error);
}
