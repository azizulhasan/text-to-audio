/**
 * TTS-417: shared cases for the audio load guard, run by Free and Pro.
 * A fake <audio> whose first load is cancelled, and a fake Plyr that passes
 * the media's events on (as Plyr does) and can swap in a new element.
 */
import assert from 'node:assert/strict';

export class FakeMedia extends EventTarget {
    constructor(url, outcomes = ['ok'], { viaSourceChild = false, errorOnFail = true } = {}) {
        super();
        this.url = url;
        this.viaSourceChild = viaSourceChild;
        this.outcomes = [...outcomes];
        this.errorOnFail = errorOnFail;
        this.readyState = 0;
        this.networkState = 0;
        this.paused = true;
        this.loads = 0;
        this.plays = 0;
        this.plyr = null;
    }
    getAttribute(name) { return name === 'src' && !this.viaSourceChild ? this.url || null : null; }
    querySelector(sel) {
        if (!this.viaSourceChild || !sel.startsWith('source')) { return null; }
        return { getAttribute: (k) => (k === 'src' ? this.url : null) };
    }
    emit(type) {
        this.dispatchEvent(new Event(type));
        this.plyr?.forward(type);
    }
    /** Run the browser's load: the next outcome says how it ends. */
    start() {
        this.emit('loadstart');
        const outcome = this.outcomes.length ? this.outcomes.shift() : 'ok';
        if (outcome === 'ok') {
            this.readyState = 4;
            this.networkState = 1;
            this.emit('loadeddata');
            this.emit('canplay');
        } else {
            // The cancelled request: nothing loaded, the browser gave up.
            this.readyState = 0;
            this.networkState = 3;
            if (this.errorOnFail) {
                this.dispatchEvent(new Event('error')); // a <source> error does not reach Plyr
            }
        }
    }
    load() {
        this.loads += 1;
        this.paused = true;
        this.networkState = 3; // resource selection starts at NO_SOURCE, synchronously
        this.readyState = 0;
        this.start();
    }
    play() {
        this.plays += 1;
        if (this.paused) {
            this.paused = false;
            this.emit('play');
        }
        return Promise.resolve();
    }
}

export class FakePlyr {
    constructor(media) { this.handlers = {}; this.attach(media); }
    attach(media) { this.media = media; media.plyr = this; }
    on(type, fn) { (this.handlers[type] ||= []).push(fn); }
    forward(type) { (this.handlers[type] || []).forEach((fn) => fn(new Event(type))); }
}

export function fakeClock() {
    let t = 0;
    let id = 0;
    const timers = new Map();
    return {
        now: () => t,
        schedule: (fn, ms) => { id += 1; timers.set(id, { fn, at: t + ms }); return id; },
        cancel: (key) => timers.delete(key),
        advance(ms) {
            const end = t + ms;
            for (;;) {
                const due = [...timers.entries()].filter(([, v]) => v.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
                if (!due) { break; }
                timers.delete(due[0]);
                t = due[1].at;
                due[1].fn();
            }
            t = end;
        },
    };
}

function setUp(guardAudioLoad, media, opts = {}) {
    const plyr = new FakePlyr(media);
    const clock = fakeClock();
    guardAudioLoad({
        getMedia: () => plyr.media,
        on: (type, fn) => plyr.on(type, fn),
        isBusy: opts.isBusy,
        schedule: clock.schedule,
        cancel: clock.cancel,
        now: clock.now,
    });
    return { plyr, clock };
}

const URL_ = 'https://site.test/wp-content/uploads/post.mp3?v=1';

export function cases(test, { guardAudioLoad, isAudioStuck }) {
    test('TTS-417: a first load that is cancelled with an error is loaded again and plays', () => {
        const media = new FakeMedia(URL_, ['cancel', 'ok'], { viaSourceChild: true });
        const { clock } = setUp(guardAudioLoad, media);
        media.load();                 // the player points at the new MP3
        media.play();                 // the visitor already pressed Play
        clock.advance(5000);
        assert.equal(media.readyState, 4, 'the audio loaded');
        assert.ok(media.loads >= 2, 'load() ran again');
        assert.equal(media.paused, false, 'and it plays');
    });

    test('TTS-417: a cancelled load with no error event is caught by the stall check', () => {
        const media = new FakeMedia(URL_, ['cancel', 'ok'], { errorOnFail: false });
        const { clock } = setUp(guardAudioLoad, media);
        media.load();
        clock.advance(10000);
        assert.equal(media.loads, 2);
        assert.equal(media.readyState, 4);
    });

    test('TTS-417: Play on audio stuck at NO_SOURCE loads it first, then plays', () => {
        const media = new FakeMedia(URL_, ['cancel', 'ok'], { errorOnFail: false });
        const { plyr } = setUp(guardAudioLoad, media, { isBusy: () => false });
        // Stuck before the guard could see a load start (no loadstart reached it).
        media.readyState = 0;
        media.networkState = 3;
        media.outcomes = ['ok'];
        media.play();
        assert.equal(media.loads, 1, 'load() before play');
        assert.equal(media.readyState, 4);
        assert.equal(media.paused, false);
        assert.ok(plyr);
    });

    test('TTS-417: at most 2 retries for one URL', () => {
        const media = new FakeMedia(URL_, ['cancel', 'cancel', 'cancel', 'cancel', 'cancel']);
        const { clock } = setUp(guardAudioLoad, media);
        media.load();
        clock.advance(60000);
        assert.equal(media.loads, 3, 'the first load and two retries');
    });

    test('TTS-417: a player that loads fine is left exactly as it was', () => {
        const media = new FakeMedia(URL_, ['ok']);
        const { clock } = setUp(guardAudioLoad, media);
        media.load();
        media.play();
        media.dispatchEvent(new Event('pause'));
        clock.advance(60000);
        assert.equal(media.loads, 1);
        assert.equal(media.plays, 1);
    });

    test('TTS-417: no source yet (made on first play) is not touched', () => {
        const media = new FakeMedia('', ['cancel'], { errorOnFail: false });
        media.networkState = 3;
        const { clock } = setUp(guardAudioLoad, media);
        media.play();
        clock.advance(60000);
        assert.equal(media.loads, 0);
        assert.equal(isAudioStuck(media), false);
    });

    test('TTS-417: follows the new <audio> Plyr swaps in when its source is set', () => {
        const old = new FakeMedia(URL_, ['ok']);
        const { plyr, clock } = setUp(guardAudioLoad, old);
        old.load();
        const fresh = new FakeMedia(URL_ + '2', ['cancel', 'ok']);
        plyr.attach(fresh);           // plyr.source = {...}
        fresh.load();
        clock.advance(10000);
        assert.equal(fresh.readyState, 4);
        assert.equal(fresh.loads, 2);
        assert.equal(old.loads, 1);
    });

    test('TTS-417: while parts play, error retries are left to the progressive player', () => {
        const media = new FakeMedia(URL_, ['cancel', 'ok']);
        const { clock } = setUp(guardAudioLoad, media, { isBusy: () => true });
        media.load();
        clock.advance(60000);
        assert.equal(media.loads, 1);
    });

    test('TTS-417: stuck means a source and nothing loaded, never a load in progress', () => {
        const m = new FakeMedia(URL_);
        m.networkState = 3; m.readyState = 0;
        assert.equal(isAudioStuck(m), true);
        m.networkState = 2;
        assert.equal(isAudioStuck(m), false, 'still fetching');
        m.networkState = 1;
        assert.equal(isAudioStuck(m), false, 'preload none, waiting for Play');
        m.networkState = 3; m.readyState = 1;
        assert.equal(isAudioStuck(m), false, 'something loaded');
    });
}
