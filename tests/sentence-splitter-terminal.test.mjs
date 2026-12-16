/**
 * TTS-399 guard: technical posts (terminal commands, file paths, version
 * numbers, numbered steps) must split into the same sentences the audio
 * speaks. A dot inside "~/.bashrc", "sources.list.d" or "24.04" has no space
 * after it, so it never ends a sentence; "e.g." stays inside its sentence.
 * The text below is synthetic, shaped like the reported post. This passes on
 * 2.4.1 and on the TTS-396 splitter: the reported drift is not a split error.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { splitSentences } from '../admin/js/tts/sentence-splitter.js';

test('commands, paths, versions and numbered steps split like the spoken text', () => {
    const text = 'Part 1: Understand the computer. 1. Identify the system. Check. '
        + 'Open ~/.bashrc in a text editor. Read /etc/os-release and note VERSION_ID. '
        + 'Ubuntu 24.04 and Mint 22.1 use APT. Run sudo apt update, e.g. weekly. '
        + 'Type ls -lah . to include hidden files. Files in /etc/apt/sources.list.d/ list extra sources. '
        + 'Press Ctrl+Alt+T. Working directory: the location the shell uses.';

    assert.deepEqual(splitSentences(text), [
        'Part 1: Understand the computer.',
        '1.',
        'Identify the system.',
        'Check.',
        'Open ~/.bashrc in a text editor.',
        'Read /etc/os-release and note VERSION_ID.',
        'Ubuntu 24.04 and Mint 22.1 use APT.',
        'Run sudo apt update, e.g. weekly.',
        'Type ls -lah . to include hidden files.',
        'Files in /etc/apt/sources.list.d/ list extra sources.',
        'Press Ctrl+Alt+T.',
        'Working directory: the location the shell uses.',
    ]);
});
