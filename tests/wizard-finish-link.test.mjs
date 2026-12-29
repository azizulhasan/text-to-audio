/**
 * TTS-431 regression tests: the last wizard page opens a post that has the player.
 * Run with: npm test
 *
 * The link was made for the post type saved before the wizard ran, so choosing
 * Pages in step 1 led to a post without a player, or to the home page.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const source = (path) => readFileSync(join(root, path), 'utf8').replace(/\r\n/g, '\n');
const helper = async () => {
    const full = join(root, 'src/dashboard/welcome/publishedPosts.js');
    assert.ok(existsSync(full), 'publishedPosts.js exists');
    return (await import(pathToFileURL(full).href)).publishedPosts;
};

const DATA = {
    post_types: [
        { slug: 'post', label: 'Posts', count: 3 },
        { slug: 'page', label: 'Pages', count: 2 },
        { slug: 'product', label: 'Products', count: 0 },
    ],
    latest_post_url: 'https://example.com/newest-post/',
    latest_post_urls: { post: 'https://example.com/newest-post/', page: 'https://example.com/newest-page/', product: '' },
};

test('the link follows the type picked in step 1, not the saved one', async () => {
    const publishedPosts = await helper();
    assert.equal(publishedPosts(DATA, 'page').url, 'https://example.com/newest-page/');
    assert.equal(publishedPosts(DATA, 'page').label, 'Pages');
    assert.equal(publishedPosts(DATA, 'post').url, 'https://example.com/newest-post/');
});

test('nothing published: no link at all, never the home page or another type', async () => {
    const publishedPosts = await helper();
    assert.deepEqual(publishedPosts(DATA, 'product'), { label: 'Products', count: 0, url: '' });
    assert.deepEqual(publishedPosts(DATA, 'unknown'), { label: 'unknown', count: 0, url: '' });
    assert.deepEqual(publishedPosts({ post_types: [], latest_post_urls: [] }, 'post'), { label: 'post', count: 0, url: '' });
});

test('the last page shows the link before and after Go Live, or says nothing is published', () => {
    const step = source('src/dashboard/welcome/steps/StepFinish.js');
    assert.doesNotMatch(step, /latest_post_url\b/, 'the old single address is not used');
    const [live, staging] = step.slice(step.indexOf('{goneLive ? (')).split(') : (\n');
    for (const [name, part] of [['after Go Live', live], ['before Go Live', staging]]) {
        assert.match(part, /href=\{published\.url\}/, `${name}: link to the player`);
        assert.match(part, /\{nothingPublished\}/, `${name}: the short line`);
    }
});

test('step 1 says when nothing is published in the selected type', () => {
    const step = source('src/dashboard/welcome/steps/StepPostType.js');
    assert.match(step, /\{selected\.count === 0 && \(/);
});
