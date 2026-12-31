/**
 * TTS-431: the post the wizard shows the player on, for the post type picked in
 * step 1. The address used to be made for the type saved before the wizard ran,
 * so choosing Pages led to a post without a player.
 *
 * @param {Object} data     window.ttsWizardData.
 * @param {string} postType Slug picked in step 1.
 * @returns {{label: string, count: number, url: string}} url is '' when there is nothing to open.
 */
export function publishedPosts(data, postType) {
    const wizard = data || {};
    const type = (wizard.post_types || []).find((pt) => pt.slug === postType);

    return {
        label: type ? type.label : postType,
        count: type ? Number(type.count) || 0 : 0,
        url: (wizard.latest_post_urls || {})[postType] || '',
    };
}
