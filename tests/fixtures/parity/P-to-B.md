# P to B: what changed between production and the step-0 base (TTS-378 step 0)

- **P (production):** Free `release/2.4.2` (f72b35e6), Pro `release/3.5.2` (2cfbd8ec).
- **B (the base the SDK work starts from):** the `feature/TTS-347` tips. Free is 24e91c00 and Pro is eb398ab9.

**How it was recorded.** The step-0 parity tests ran against P in throw-away detached worktrees, and their output was compared with the B goldens in `tests/fixtures/parity/free/` and `../pro/`. The Node tests were copied in unchanged. Three PHPUnit tests needed small changes, made in the throw-away copy only:
- the route list was taken from the B golden, so B's routes are asked on P;
- `job_text` is shown as absent when `TTA\Cloud\Jobs` does not exist;
- the off meta key was written literally.

Pro's PHP scripts load the dev site's installed Pro (B). Running them on P would have meant switching the dev site's plugins, so for Pro the PHP side was compared from the code (route lists, files), not from recorded answers.

After step 0, every difference below is the baseline. A later SDK step may change one of them only with Uma's yes. Any other change shown by a golden is a regression.

## Equal in P and B (checked by recording)

| What | Result |
|---|---|
| **Text collection.** `the_content` and `tta_clean_content` of the 7 fixed posts (bengali, block, classic, emoji, long > 5,000, page-builder, shortcodes) | **equal** |
| `TTA_Speech::payload()` | **equal** |
| Free player batch cuts (`splitIntoBatches`, at 400/1500 and 1500/1500, all fixed texts) | **equal** |
| Pro batch sizes per player (`BATCH_PLAYERS` 3 to 7) and `findBatchSplitPoint` cuts | **equal** |
| Globals Pro reads from Free (`window.TextToSpeech`, `TTS`, `BrowserSupport`, `AtlasVoiceHighlighter`, `AtlasVoiceAliasEngine`, `AtlasVoiceAnalytics`, `AtlasVoicePlayerInsights`) | **equal** |
| `/tta/v1/gtts` (player 3) synthesize request: method, URL `<service>/v1/synthesize?raw=1`, timeout, body `{text, lang, engine, ref, total_chars}` | **equal** |
| Player 3 file names, the `TTA*` upload folders, meta `tts_mp3_file_urls`, `tts_is_mp3_file_url_exists`, `_atlasvoice_audio_hashes`, and the `.skip` file of a skipped part | **equal** |
| Player 3 answers: not active, missing post, bad title, missing parameters, too long, not connected, quota, skipped, stored, completed, already made | **equal** |
| Every `tta/v1` route that P's dashboard calls (`src/dashboard`) | **still registered on B** (`record` and `trend_data` are not registered on P either: nothing changed) |
| Every `tta_pro/v1` route of P | **still registered on B** |

## Differences P → B

| # | Where | P | B | Ticket |
|---|---|---|---|---|
| 1 | Free admin screens | old dashboard (`src/dashboard`) | new admin app (`src/admin-app`), which calls 41 `tta/v1` routes. 38 of them are new on B (admin-ui, advanced, ai-notice, areas, cloud/*, credit, embed, health, home, languages, library, look, placement, plans, post-panel/{id}, privacy, pronunciation, providers, read-along, report, setup, text, tracking, versions, voice, where, words…); the full list is in `free/rest-shapes.json`. The old routes stay. | TTS-372 (admin app stack), TTS-347 (screens) |
| 2 | Free boot payload | no `Admin_App::boot_data()` | the boot payload of the new admin app; its shape is in `free/boot-payload.json` | TTS-372 / TTS-347 |
| 3 | Pro boot payload | no `atlasvoice_admin_app_boot_data` filter | Pro adds `proLicence` and `atlasvoiceExtraVoices` (`pro/boot-payload.json`) | TTS-347 |
| 4 | Pro REST | 41 route paths | 7 more: `area-rules/posts`, `area-rules/stop` (TTS-347), `library/bulk` (TTS-354), `providers`, `providers/storage`, `voice/engine`, `voice/languages` (TTS-347) | TTS-347, TTS-354 |
| 5 | Header of the player 3 service request | `X-AtlasVoice-Client: wordpress/<v>` | `wordpress/<v> sdk/<v>`, plus a new `X-Request-Id` | TTS-378 (SDK core and WordPress adapter, commits 83a64104 and d4069137) |
| 6 | Player 3 answer when another visitor is making the audio | `locked`, without part | `locked` with `part` and `parts` (which part the other run is at) | TTS-347 |
| 7 | Player 3 when audio is switched off for one post (`_atlasvoice_audio_off`) | key unknown, so the request goes on | answer `audio_off_for_post` | TTS-347 (post editor panel, 21b03855) |
| 8 | Audio jobs on AtlasVoice Cloud: `TTA\Cloud\Jobs`, `POST /v1/jobs`, poll, download, meta `_atlasvoice_cloud_jobs`, file `post-<id>-<lang>-<hash>.mp3` | absent | new (`free/cloud-requests.json`) | TTS-378 (f0b1de3d), TTS-354 (first play is one job) |
| 9 | `Jobs::text_for_post()` (the text an audio job sends) | absent | new. It keeps raw `[caption]` and unknown shortcodes, unlike `tta_clean_content`. Recorded as is; see the open request below | TTS-378 / TTS-354 |
| 10 | Free statics read by Pro | `ProgressivePlayer`, `RestNonce`, `BrowserVoiceFallback` | also `EditorNote` (TTS-347) and `AudioJob` (TTS-354) | TTS-347, TTS-354 |
| 11 | New code that P does not have | — | Free `includes/Cloud/*`, `includes/Library/*`, `libs/AtlasVoice/Sdk/*`, `api/First_Play_Controller.php`, Free player 3 (TTS-314). Pro `Cloud_Voice`, `TTA_Pro_Providers`, `TTA_Pro_Voice_Engine`, `TTA_Pro_Audio_Bulk`, `TTA_Pro_Cloud_Jobs`, `TTA_Pro_Area_Rules` | TTS-314, TTS-266/347, TTS-354, TTS-378 |
| 12 | New options, meta and transients | — | `tta_audio_settings`, `_atlasvoice_audio_off`, `_atlasvoice_cloud_jobs`, `atlasvoice_cloud_account`, `atlasvoice_cloud_voices_*`, `atlasvoice_cloud_file_hosts`, `atlasvoice_cloud_state_*`, `atlasvoice_audio_error_*`. No P key was renamed or removed. | TTS-347, TTS-354, TTS-378 |

## Not compared

- Pro provider requests (OpenAI, ElevenLabs, Google), Pro route answers, and Pro files and meta, P against B, by recording. These need the dev site to run P's Pro; they were not compared, so the dev site stays as it is. B's side is recorded, so later steps are guarded:
  - `pro/provider-requests.json`: ChatGPT and ElevenLabs requests, the answers 'Im other batch' and "I'm last batch", the files and `tts_mp3_file_urls`;
  - `pro/google-library-requests.json`: the token request and `v1/text:synthesize` sent by the Google library;
  - `pro/route-answers.json` (TTS-378 F2): gctts on its timed path (`v1beta1` with SSML marks) and `/gtts` through Free's AtlasVoice service, two batches each; both "locked" answers (another visitor's run: `status` true for gtts, chat_gpt and elevenlabs, no `status` for gctts; another request making the batch: no `status`, except gtts through Free); the OpenAI `openai_error_<code>: <body>` answer and the ElevenLabs error (`status` false, `data.debug`); the ElevenLabs voices, voice and usage routes and the ChatGPT and Google usage routes;
  - `pro/rest-shapes.json` and `pro/rest-shapes-saved.json` (TTS-378 N2): two fixed states of the Pro REST answers. `rest-shapes.json` is "never saved": the listening screen was never saved (the ElevenLabs stability, similarity and style are answered as "") and there is no SEO preview. `rest-shapes-saved.json` is "saved + measured": the screen's own save was run once (the numbers are answered as numbers) and the latest post with audio has a measured length (the SEO preview has `measured`); it holds `voice/engine` and `seo-data` only.
  - `pro/files-and-meta.json` (TTS-378 F2): the read-along files of Google and ElevenLabs (`<title>-<n>.avtim.json` per batch, stitched into `<title>.json`, shapes only), the Cloud Storage upload and signed-URL shape, the object folder per player, and the regenerate flag on gctts, gtts, chat_gpt and ElevenLabs (`is_regenerate_file` false and true: the made file kept and no provider call, or deleted and one call). The routes' forced `$decoded_body['regenerate_file'] = true` is not pinned because nothing reads it: setting it false or removing it changes no answer, file, request or hook (full Pro run 877/0 both ways, TTS-378 N3). With the step-0 Free, `/gtts` hands the batch to Free before that line, and Free's `TTA_GTTS_Generation` does the regenerate delete.
- Not recorded: gctts with read-along off (Google's library over Guzzle; `google-library-requests.json` holds the request it builds), the route's own Cloud Storage call (its client builds its own Guzzle client, and a failed upload starts the site's real backoff), and player 7 (`atlasvoice_synthesize()`, another session's code).
- The player in a real browser (the Playwright recorder in the plan): not built in step 0.
