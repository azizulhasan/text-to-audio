/**
 * TTS-394: the Settings card's data after asking the service again.
 *
 * The card starts from tta_obj.atlasvoiceTts, made when the page loaded. A
 * site that was waiting for the email confirmation kept saying "Waiting for
 * your email" after the owner had confirmed, because only Listening asked the
 * service again. The card now asks once and merges the answer in here.
 *
 * @param {Object}      summary tta_obj.atlasvoiceTts (dashboard_summary()).
 * @param {Object|null} state   public_state() from tta/v1/atlasvoice_service.
 * @return {Object} The summary with the fresh connection state.
 */
export function settingsCardState(summary, state) {
    if (!summary || !state || typeof state !== 'object') {
        return summary;
    }

    return {
        ...summary,
        connected: !!state.connected,
        pending: !!state.connected && !!state.pendingApproval,
        usage: state.usageSummary || summary.usage,
        cta: state.upgradeCta || summary.cta,
        pausedReason: typeof state.pausedReason === 'string' ? state.pausedReason : summary.pausedReason,
        pausedUntil: typeof state.pausedUntil === 'number' ? state.pausedUntil : summary.pausedUntil,
    };
}
