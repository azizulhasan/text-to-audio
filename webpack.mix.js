const mix = require('laravel-mix');


mix.js('src/dashboard/index.js', 'admin/js/build/text-to-audio-dashboard-ui.min.js').react();
mix.js('src/dashboard/welcome.js', 'admin/js/build/tts-welcome-wizard.min.js').react();

// TTS-249 (T2): the frontend pro-button (players 2..6) moved to the Pro plugin,
// which now builds text-to-audio-pro-button.min.js from its own source. Free no
// longer builds it — no player-2..6 code ships in the free ZIP.
mix.js('src/dashboard/css-selectors.js', 'admin/js/build/tts-css-selectors.min.js').react();
mix.js('src/dashboard/bulk-mp3-file-ui.js', 'admin/js/build/tts-bulk-mp3-file-ui.min.js').react();



// TTS-321: the entry adds the MP3 players' progressive-play base to TextToSpeech.
mix.js('admin/js/TextToSpeech.bundle.js', 'admin/js/build/TextToSpeech.min.js');
// TTS-319: pronunciation rules alone, for pages without a player (Pro Bulk MP3).
mix.js('admin/js/tts-alias-engine.js', 'admin/js/build/tts-alias-engine.min.js');

mix.js('admin/js/text-to-audio-button.js', 'admin/js/build/text-to-audio-button.min.js');
// TTS-351: QR code for "Test on your phone" in the front-end staging note (admins, staging only).
mix.js('admin/js/tts-staging-phone-preview.js', 'admin/js/build/tts-staging-phone-preview.min.js');

// TTS-314: player 3 (AtlasVoice TTS), Free's MP3 player. Plyr (MIT) is bundled
// from npm and its stylesheet copied locally: no CDN (wp.org Guideline 8).
mix.js('admin/js/AtlasVoiceMp3Player.js', 'admin/js/build/atlasvoice-mp3-player.min.js');
// TTS-378 step 4: the JS core's audio part, loaded only with player 3 (before it).
mix.js('admin/js/atlasvoice-sdk-audio.js', 'admin/js/build/atlasvoice-sdk-audio.min.js');
mix.copy('node_modules/plyr/dist/plyr.css', 'admin/css/vendor/plyr.css');

mix.js('admin/js/AtlasVoiceAnalytics.js', 'admin/js/build/AtlasVoiceAnalytics.min.js');
mix.js('admin/js/AtlasVoicePlayerInsights.js', 'admin/js/build/AtlasVoicePlayerInsights.min.js');

// TTS-238: AtlasVoice content extractor engine + visual picker.
mix.js('src/extractor/tts-extractor-engine.js', 'admin/js/build/tts-extractor-engine.min.js');
mix.js('src/picker/tts-picker.js', 'admin/js/build/tts-picker.min.js');

// TTS-266: the post edit screen's audio panel (list / play / delete / replace).
// Built without JSX and with wp.element + wp.components as externals -- see the
// note in the externals block below.
mix.js('src/metabox/index.js', 'admin/js/build/atlasvoice-audio-panel.min.js');



const path = require('path');
const fs = require('fs');

mix.webpackConfig({
    // TTS-266: the audio panel imports @wordpress/element and @wordpress/components.
    // Neither is installed here, and neither should be -- both are core-registered
    // scripts declared as enqueue dependencies. Mapping them to the wp globals keeps
    // ONE React on the page; bundling a second copy from node_modules is what
    // produces "invalid hook call". No other bundle imports these two.
    externals: {
        '@wordpress/element': ['wp', 'element'],
        '@wordpress/components': ['wp', 'components'],
    },
    output: {
        // TTS-249: content-hashed chunk filenames so each build produces uniquely
        // named lazy chunks. Without this, the static `tab-*.chunk.js` names never
        // change, so browsers cache them forever and existing users never see new
        // dashboard UI on upgrade (the main bundle's ?ver= cache-buster does NOT
        // propagate to webpack's chunk URLs). The hash changes only when a chunk's
        // content changes, so the main bundle re-fetched on the ?ver bump points at
        // the new chunk name → guaranteed cache-miss → fresh fetch.
        //
        // TTS-253: but ONLY hash in production. In dev/watch every rebuild changes the
        // hash AND the MoveChunksPlugin (below) deletes the old chunk, so an already-
        // open dashboard whose runtime still points at the previous hash throws
        // `ChunkLoadError: Loading chunk failed` when you click a not-yet-loaded tab.
        // Stable dev names are overwritten in place (never deleted), so the open
        // dashboard keeps resolving them. Prod keeps the hash for cache-busting.
        chunkFilename: process.env.NODE_ENV === 'production'
            ? 'chunks/[name].[contenthash].chunk.js'
            : 'chunks/[name].chunk.js',
    },
    plugins: [
        {
            apply(compiler) {
                compiler.hooks.afterEmit.tap('MoveChunksPlugin', () => {
                    const srcDir = path.resolve(__dirname, 'chunks');
                    const destDir = path.resolve(__dirname, 'admin/js/build/chunks');
                    if (!fs.existsSync(srcDir)) return;
                    if (!fs.existsSync(destDir)) {
                        fs.mkdirSync(destDir, { recursive: true });
                    } else {
                        // TTS-249: clear stale content-hashed chunks before copying the
                        // fresh build, so old hashes don't accumulate in the folder and
                        // bloat the release ZIP.
                        fs.readdirSync(destDir).forEach(file => {
                            try { fs.unlinkSync(path.join(destDir, file)); } catch (e) { /* ignore */ }
                        });
                    }
                    fs.readdirSync(srcDir).forEach(file => {
                        fs.copyFileSync(
                            path.join(srcDir, file),
                            path.join(destDir, file)
                        );
                        fs.unlinkSync(path.join(srcDir, file));
                    });
                    // Remove empty source directory.
                    try { fs.rmdirSync(srcDir); } catch (e) { /* ignore */ }
                });
            },
        },
    ],
});
