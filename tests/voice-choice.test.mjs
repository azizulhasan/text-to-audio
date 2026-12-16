/**
 * TTS-410 regression tests for the voice used when the saved voice is missing.
 * Run with: npm test
 *
 * Chrome lists the voices installed on the device first and its online "Google"
 * voices last. The old rule kept the last voice of the language, so a French
 * site always read with the online voice (les-aramons.org).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chooseVoice } from '../admin/js/tts/voice-choice.js';

// Chrome on Windows with a French voice installed, in Chrome's own order.
const FRENCH = [
    { name: 'Microsoft Paul - French (France)', lang: 'fr-FR', localService: true },
    { name: 'Microsoft Claude - French (Canada)', lang: 'fr-CA', localService: true },
    { name: 'Google français', lang: 'fr-FR', localService: false },
];

test('the saved voice is used when the device has it', () => {
    assert.equal(chooseVoice(FRENCH, 'Google français', 'fr-FR').name, 'Google français');
});

test('a missing saved voice falls back to a device voice in the exact language, not the online one', () => {
    assert.equal(chooseVoice(FRENCH, 'Microsoft Julie - French (France)', 'fr-FR').name, 'Microsoft Paul - French (France)');
});

test('the exact language wins over a related one (fr-CA site gets the Canadian voice)', () => {
    assert.equal(chooseVoice(FRENCH, 'missing', 'fr-CA').name, 'Microsoft Claude - French (Canada)');
});

test('an underscore locale (fr_FR) matches too', () => {
    assert.equal(chooseVoice(FRENCH, 'missing', 'fr_FR').name, 'Microsoft Paul - French (France)');
});

test('with only an online voice in the exact language, that voice is used', () => {
    const voices = [
        { name: 'Microsoft Claude - French (Canada)', lang: 'fr-CA', localService: true },
        { name: 'Google français', lang: 'fr-FR', localService: false },
    ];
    assert.equal(chooseVoice(voices, 'missing', 'fr-FR').name, 'Google français');
});

test('no exact language: a device voice of the family wins', () => {
    const voices = [
        { name: 'Google français', lang: 'fr-FR', localService: false },
        { name: 'Microsoft Claude - French (Canada)', lang: 'fr-CA', localService: true },
        { name: 'Google français Canada', lang: 'fr-CA', localService: false },
    ];
    assert.equal(chooseVoice(voices, 'missing', 'fr-BE').name, 'Microsoft Claude - French (Canada)');
});

test('no device voice and no exact language: the last voice, as before', () => {
    const voices = [
        { name: 'Google français', lang: 'fr-FR', localService: false },
        { name: 'Google français Canada', lang: 'fr-CA', localService: false },
    ];
    assert.equal(chooseVoice(voices, 'missing', 'fr-BE').name, 'Google français Canada');
});

test('an empty list gives null', () => {
    assert.equal(chooseVoice([], 'x', 'fr-FR'), null);
    assert.equal(chooseVoice(undefined, 'x', 'fr-FR'), null);
});

test('the player (BrowserSupport) uses this rule: French site with a missing voice gets the device voice', async () => {
    globalThis.window = globalThis.window || {}; // the module registers window.BrowserSupport
    const { default: BrowserSupport } = await import('../admin/js/tts/BrowserSupport.js');
    const browser = new BrowserSupport({}, FRENCH, 'fr-FR', 'Microsoft Julie - French (France)');
    assert.equal(browser.getVoice(), 'Microsoft Paul - French (France)');
    assert.equal(browser.getLanguage(), 'fr-FR');
});
