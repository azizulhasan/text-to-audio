/**
 * TTS-423: "Who Can Generate MP3 File" says what is true with "Visitors" on and
 * off, and shows the choice by its name. Run with: npm test
 * MultiSelect needs jsdom, react and @babel; ATLASVOICE_NODE_MODULES names their
 * folder when the worktree has none.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, register } from 'node:module';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

register('./fixtures/player-loader.mjs', import.meta.url);
const read = (file) => readFileSync(new URL('../' + file, import.meta.url), 'utf8');
const { VISITORS, generateHelpText } = await import('../src/dashboard/components/dashboard/customize/button/audioMakers.js');
const offered = { administrator: 'Administrator', [VISITORS]: 'Visitors' };
const off = "Only for posts they can edit. Administrators can always generate. Visitors hear saved audio, or their browser's voice when a post has none.";

test('the choice has the name PHP saves', () => {
    assert.match(read('includes/Audio/Audio_Makers.php'), new RegExp(`const VISITORS = '${VISITORS}';`));
});

test('off: the text of before, word for word', () => {
    for (const chosen of [['administrator'], [], undefined]) {
        assert.equal(generateHelpText(chosen, offered), off);
    }
});

test('on: first play, whose credit, a daily limit, and no promise it cannot keep', () => {
    const on = generateHelpText(['administrator', VISITORS], offered);
    for (const said of ['Visitors: the first play of a post without audio makes its MP3.', 'your own voice credit', 'a daily limit', "If no MP3 can be made, they hear their browser's voice."]) {
        assert.ok(on.includes(said), said);
    }
    assert.ok(!on.includes('Visitors hear saved audio'));
    assert.doesNotMatch(on, /\b\d/, 'a site can change the numbers with a filter');
});

test('chosen but not offered (an older Pro): visitors do not make audio, and the text says so', () => {
    assert.equal(generateHelpText(['administrator', VISITORS], { administrator: 'Administrator' }), off);
    assert.equal(generateHelpText([VISITORS], undefined), off);
});

const folders = [process.env.ATLASVOICE_NODE_MODULES, fileURLToPath(new URL('../node_modules', import.meta.url))].filter(Boolean);
const load = (name) => {
    for (const folder of folders) {
        try { return createRequire(path.join(folder, 'x.js'))(name); } catch (e) { /* next folder */ }
    }
    return null;
};
const [React, ReactDOM, babel, jsdom, env, react] = ['react', 'react-dom', '@babel/core', 'jsdom', '@babel/preset-env', '@babel/preset-react'].map(load);
const skip = !(React && ReactDOM && babel && jsdom && env && react) && 'react, @babel or jsdom not found';

/** The real MultiSelect on a page; `press(text)` clicks a pill. */
function select(selectedItems, labels) {
    const { window } = new jsdom.JSDOM('<div id="root"></div>');
    window.scrollTo = () => {};
    // jsdom has no innerText.
    Object.defineProperty(window.HTMLElement.prototype, 'innerText', { get() { return this.textContent; } });
    Object.assign(globalThis, { window, document: window.document, React });
    const { code } = babel.transformSync(read('src/dashboard/components/context/MultiSelect.js'), { presets: [[env, { targets: { node: 'current' } }], react], plugins: [], filename: 'MultiSelect.js', babelrc: false, configFile: false });
    const module = { exports: {} };
    new Function('module', 'exports', 'require', code)(module, module.exports, (name) => ({ react: React, '@wordpress/i18n': { __: (s) => s }, './utilities': { isObject: (o) => typeof o === 'object' && !Array.isArray(o) }, '../../proUrl': { proUrl: () => '' } }[name] || { default() {} }));
    const changed = [];
    const root = window.document.getElementById('root');
    ReactDOM.render(React.createElement(module.exports.MultiSelect, { name: 'x', id: 'x', selectionLimit: 100, options: offered, selectedItems, labels, onChange: (items) => changed.push(items) }), root);
    const pills = () => [...root.querySelectorAll('.item-pill')];
    return { changed, texts: () => pills().map((p) => p.textContent), press: (text) => pills().find((p) => p.textContent === text).dispatchEvent(new window.MouseEvent('click', { bubbles: true })) };
}

test('the pill says "Visitors", and pressing it takes the choice away', { skip }, () => {
    const field = select(['administrator', VISITORS], { [VISITORS]: 'Visitors' });
    assert.deepEqual(field.texts(), ['administrator', 'Visitors']);
    field.press('Visitors');
    assert.deepEqual(field.changed, [['administrator']]);
    assert.deepEqual(field.texts(), ['administrator']);
});

test('fields without names work as before, with numbers too', { skip }, () => {
    const field = select(['all', 12]);
    assert.deepEqual(field.texts(), ['all', '12']);
    field.press('12');
    assert.deepEqual(field.changed, [['all']]);
});

test('the screen uses both', () => {
    const screen = read('src/dashboard/components/dashboard/customize/button/TTSCustomizationButton.js');
    assert.match(screen, /labels=\{\{ \[VISITORS\]: __\("Visitors", "text-to-audio"\) \}\}/);
    assert.match(screen, /\{generateHelpText\(\s*listeningBtnStyle\?\.buttonSettings\?\.who_can_generate_mp3_file \|\| generateRoles\.defaults,\s*generateRoles\.options\s*\)\}/);
});
