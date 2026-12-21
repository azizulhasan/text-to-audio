/**
 * Setup wizard, step 6: the "Install AtlasMCP" box and the install itself.
 *
 * No installer code of ours: the plugin comes from WordPress.org through
 * core's own REST route (wp/v2/plugins), which checks install_plugins /
 * activate_plugins itself (wp.org Guideline 8). Plain functions with no
 * React or WordPress imports, so tests can run them in Node.
 */

/**
 * Which action the wizard can do for this user: 'install', 'activate' or ''
 * (already active, no permission, or multisite, where only the network admin
 * manages plugins and the finish screen keeps its link instead).
 *
 * @param {Object|undefined} promo TTA_Helper::get_atlasmcp_promo().
 * @return {string}
 */
export function atlasMcpWizardAction(promo) {
    if (!promo || !promo.inline_action) {
        return '';
    }
    return promo.inline_action === 'install' || promo.inline_action === 'activate'
        ? promo.inline_action
        : '';
}

/**
 * Label of the last step's button.
 *
 * @param {string}  action   atlasMcpWizardAction().
 * @param {boolean} checked  The box is ticked.
 * @param {Function} __      wp.i18n's __ (passed in so this file stays import-free).
 * @return {string}
 */
export function finishButtonLabel(action, checked, __) {
    if (action && checked) {
        return action === 'activate'
            ? __('Activate and finish setup', 'text-to-audio')
            : __('Install and finish setup', 'text-to-audio');
    }
    return __('Finish setup', 'text-to-audio');
}

/**
 * Install (when needed) and activate AtlasMCP. Never throws: the wizard still
 * finishes when this fails.
 *
 * @param {Object}   promo    TTA_Helper::get_atlasmcp_promo().
 * @param {string}   restRoot rest_url(), ends with a slash.
 * @param {string}   nonce    wp_rest nonce.
 * @param {Function} fetchFn  window.fetch.
 * @return {Promise<{ok: boolean, code: string}>}
 */
export async function installAtlasMcp(promo, restRoot, nonce, fetchFn) {
    const action = atlasMcpWizardAction(promo);
    if (!action) {
        return { ok: false, code: 'not_offered' };
    }

    const isInstall = action === 'install';
    const url = restRoot + (isInstall
        ? 'wp/v2/plugins'
        : 'wp/v2/plugins/' + promo.plugin);
    const body = isInstall
        ? { slug: promo.slug, status: 'active' }
        : { status: 'active' };

    try {
        const response = await fetchFn(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
            body: JSON.stringify(body),
        });
        if (response.ok) {
            return { ok: true, code: isInstall ? 'installed' : 'activated' };
        }
        let code = 'http_' + response.status;
        try {
            const data = await response.json();
            if (data && data.code) {
                code = String(data.code);
            }
        } catch (e) {
            // Not JSON: keep the HTTP status code.
        }
        // Already installed by someone else meanwhile: activate instead.
        if (isInstall && code === 'folder_exists') {
            return installAtlasMcp({ ...promo, inline_action: 'activate' }, restRoot, nonce, fetchFn);
        }
        return { ok: false, code };
    } catch (e) {
        return { ok: false, code: 'network_error' };
    }
}
