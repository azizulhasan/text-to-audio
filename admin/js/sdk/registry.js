/**
 * text-to-speech-tts core (TTS-378): modules, transports and events.
 *
 * The one way to extend the core. A module (for example AtlasVoice Pro's timed
 * read-along) is installed with `use()`; a transport (how audio is asked for)
 * is registered by name; both talk to the rest of the page through events.
 *
 * In WordPress this is `TextToSpeech.SDK.use(...)`, in an npm app
 * `AtlasVoice.use(...)`. No global is created here: the adapter decides where
 * the SDK object lives.
 *
 * Rules that keep a page working when an extension misbehaves:
 *   - installing the same module twice does nothing the second time (a script
 *     that is loaded twice by a cache plugin must not run twice);
 *   - a module whose setup throws is not installed, and the error is reported
 *     as an event, never thrown into the player;
 *   - a listener that throws does not stop the other listeners.
 */

/** A module or transport name: short, plain, safe to show in a log. */
const NAME = /^[a-z0-9][a-z0-9._\/-]{0,63}$/i;

function assertName(name, what) {
    if (typeof name !== 'string' || !NAME.test(name)) {
        throw new TypeError(`${what} name must be 1 to 64 letters, digits, ".", "_", "-" or "/": ${String(name)}`);
    }
}

export class Registry {
    /**
     * @param {Object} [host] The object handed to each module's setup (the SDK).
     */
    constructor(host) {
        this.host = host || this;
        this._modules = new Map();
        this._transports = new Map();
        this._listeners = new Map();
    }

    /**
     * Install a module once.
     *
     * @param {{name: string, version?: string, setup: Function}} module
     *        `setup(sdk, options)` runs once; it may return a teardown function.
     * @param {Object} [options] Handed to setup as is.
     * @returns {boolean} True when it was installed now, false when it already
     *                    was or its setup failed (an "error" event says why).
     */
    use(module, options) {
        if (!module || typeof module !== 'object' || typeof module.setup !== 'function') {
            throw new TypeError('A module is an object with a name and a setup(sdk, options) function.');
        }
        assertName(module.name, 'A module');
        if (this._modules.has(module.name)) {
            return false;
        }

        let teardown;
        try {
            teardown = module.setup(this.host, options);
        } catch (error) {
            this.emit('error', { module: module.name, error });
            return false;
        }

        this._modules.set(module.name, {
            name: module.name,
            version: typeof module.version === 'string' ? module.version : '',
            teardown: typeof teardown === 'function' ? teardown : null,
        });
        this.emit('module', { name: module.name, version: this._modules.get(module.name).version });
        return true;
    }

    /** Whether a module with this name is installed. */
    has(name) {
        return this._modules.has(name);
    }

    /** The installed modules, in the order they were installed: [{name, version}]. */
    modules() {
        return [...this._modules.values()].map(({ name, version }) => ({ name, version }));
    }

    /**
     * Remove a module: its teardown runs, then it can be installed again.
     * @returns {boolean} Whether it was installed.
     */
    remove(name) {
        const entry = this._modules.get(name);
        if (!entry) {
            return false;
        }
        this._modules.delete(name);
        if (entry.teardown) {
            try {
                entry.teardown();
            } catch (error) {
                this.emit('error', { module: name, error });
            }
        }
        return true;
    }

    /**
     * Register how audio is asked for, by name (core: "host"; npm: also "cloud").
     * A later registration under the same name replaces the earlier one, so an
     * extension can wrap a transport; the old factory is handed to the new one.
     *
     * @param {string}   name
     * @param {Function} factory (options, previous) => transport
     */
    registerTransport(name, factory) {
        assertName(name, 'A transport');
        if (typeof factory !== 'function') {
            throw new TypeError('A transport factory is a function.');
        }
        const previous = this._transports.get(name) || null;
        this._transports.set(name, (options) => factory(options, previous));
        this.emit('transport', { name });
    }

    /** Make a transport by name. Throws a clear error for an unknown name. */
    transport(name, options) {
        const factory = this._transports.get(name);
        if (!factory) {
            const known = [...this._transports.keys()].join(', ') || 'none';
            throw new Error(`No transport named "${name}" (known: ${known}).`);
        }
        return factory(options || {});
    }

    /** The names of the registered transports. */
    transports() {
        return [...this._transports.keys()];
    }

    /**
     * Listen to an event.
     * @returns {Function} Call it to stop listening.
     */
    on(event, listener) {
        if (typeof listener !== 'function') {
            throw new TypeError('A listener is a function.');
        }
        if (!this._listeners.has(event)) {
            this._listeners.set(event, new Set());
        }
        this._listeners.get(event).add(listener);
        return () => this.off(event, listener);
    }

    off(event, listener) {
        const set = this._listeners.get(event);
        if (set) {
            set.delete(listener);
        }
    }

    /** Tell every listener; one that throws never stops the others. */
    emit(event, payload) {
        const set = this._listeners.get(event);
        if (!set) {
            return;
        }
        for (const listener of [...set]) {
            try {
                listener(payload);
            } catch (error) {
                if (event !== 'error') {
                    this.emit('error', { event, error });
                }
            }
        }
    }
}

export default Registry;
