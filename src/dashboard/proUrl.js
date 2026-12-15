/**
 * TTS-258 — Centralized Pro marketing URL builder.
 *
 * The UTM campaign scheme + base pages are injected from PHP via
 * wp_localize_script, so the whole plugin links to Pro consistently from one
 * source of truth. Works in both bundles:
 *   - dashboard  → window.tta_obj.pro        (utm_medium=plugin_admin)
 *   - wizard     → window.ttsWizardData.pro  (utm_medium=onboarding)
 *
 * Call sites pass a descriptive `content` slug (utm_content) so every link is
 * attributable to its exact location, e.g. proUrl('analytics_tab').
 *
 * @see TTA\TTA_Helper::get_pro_url_config()
 */

const cfg =
    (typeof window !== 'undefined' &&
        ((window.tta_obj && window.tta_obj.pro) ||
            (window.ttsWizardData && window.ttsWizardData.pro) ||
            (window.ttsObj && window.ttsObj.pro))) ||
    {};

// TTS-405: the pages and the site address come from PHP
// (TTA_Helper::get_pro_url_config); this fallback is only for a page that
// did not localize the config.
const BASES = cfg.bases || {
    pricing: 'https://atlasaidev.com/plugins/text-to-speech-pro/pricing/',
    product: 'https://atlasaidev.com/plugins/text-to-speech-pro/',
    demo: 'https://atlasaidev.com/plugins/text-to-speech-pro/demo/',
};

// TTS-405: the plans a Buy link may name; the pricing page opens its popup.
const PLANS = cfg.plans || [];

/**
 * Build a UTM-tagged Pro link.
 *
 * @param {string} content - utm_content slug for this call site (optional).
 * @param {'pricing'|'product'|'demo'|'refund'} [page='pricing'] - which Pro page.
 * @param {string} [plan] - TTS-405: e.g. '5-lifetime'; left out when unknown.
 * @returns {string}
 */
export const proUrl = (content = '', page = 'pricing', plan = '') => {
    const base = BASES[page] || BASES.pricing;
    const params = new URLSearchParams({
        utm_source: cfg.source || 'text-to-audio',
        utm_medium: cfg.medium || 'plugin_admin',
        utm_campaign: cfg.campaign || 'free_to_pro',
    });
    if (content) {
        params.set('utm_content', content);
    }
    if (plan && PLANS.indexOf(plan) !== -1) {
        params.set('plan', plan);
    }
    return base + (base.indexOf('?') === -1 ? '?' : '&') + params.toString();
};

/**
 * TTS-264 — URL of the internal (in-admin) Pro pricing page.
 *
 * Upgrade CTAs target this in-context page (lower friction, one-click Freemius
 * checkout) instead of the external marketing site. Falls back to the external
 * pricing page if the localized admin URL isn't present.
 *
 * @param {string} [content] - utm_content slug used only for the external fallback.
 * @returns {string}
 */
export const pricingPageUrl = (content = '') => {
    const o =
        (typeof window !== 'undefined' &&
            (window.tta_obj || window.ttsObj || window.ttsWizardData)) ||
        {};
    return o.pricing_url || proUrl(content, 'pricing');
};

/*
 * TTS-405: Pro's screens build their links with this same function, through
 * the shared WordPress hooks (no global of our own):
 *   wp.hooks.applyFilters('atlasvoice_pro_url', fallback, content, page, plan)
 */
if (typeof window !== 'undefined' && window.wp && window.wp.hooks) {
    window.wp.hooks.addFilter(
        'atlasvoice_pro_url',
        'text-to-audio/pro-url',
        (url, content = '', page = 'pricing', plan = '') => proUrl(content, page, plan)
    );
}

export default proUrl;
