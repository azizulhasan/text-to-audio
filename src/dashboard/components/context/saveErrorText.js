import { __ } from "@wordpress/i18n";

/**
 * TTS-333: what to tell the site owner when a settings screen could not save.
 *
 * @param {Error} err From postWithoutImage().
 * @returns {string}
 */
export const saveErrorText = (err) => err?.notLoaded
    ? __("Could not load the settings. Please reload the page, and contact support if this continues.", "text-to-audio")
    : __("There was an error saving your settings. Please try again.", "text-to-audio");
