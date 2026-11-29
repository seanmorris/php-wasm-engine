/**
 * Lazy, failure-tolerant Web Audio playback for package-local effects.
 *
 * Samples decode on demand, share an output graph, honor mute and volume state, and fail softly when browser
 * audio is unavailable or still locked.
 */
export class SamplePlayer
{
	/** PHP-Wasm module exposing decoded sample playback. */
	module;

	/** Session asset resolver used to load audio samples. */
	assets;

	/** Base package URL used to resolve sample assets. */
	packageUrl;

	/** Whether audio output is currently muted. */
	muted;

	/** Factory used to create the browser audio context. */
	contextFactory;

	/** Lazily created Web Audio context. */
	context;

	/** Decoded audio samples cached by canonical reference. */
	samples;

	/** Whether the instance is closed and rejects further work. */
	closed;


	/**
	 * Create a lazy sample cache for assets mounted in the PHP filesystem.
	 *
	 * @param {object} module php-sdl-wasm module exposing FS.readFile().
	 * @param {object} assets SessionAssets path adapter.
	 * @param {string} packageUrl Declaring package manifest URL.
	 * @param {{muted?: boolean, contextFactory?: function(): AudioContext}} [options]
	 */
	constructor(module, assets, packageUrl, options = {})
	{
		this.module = module;
		this.assets = assets;
		this.packageUrl = packageUrl;

		this.muted = Boolean(options.muted);
		this.contextFactory = options.contextFactory ?? (() => new AudioContext);
		this.context = null;
		this.samples = new Map;
		this.closed = false;
	}

	/**
	 * Create or resume the shared context after a browser user gesture.
	 * @returns {Promise<boolean>} True when an open AudioContext is available;
	 * false while muted, closed, or unsupported.
	 */
	async unlock()
	{
		if(this.closed || this.muted || typeof AudioContext === 'undefined' && !this.contextFactory) return false;

		try
		{
			this.context ??= this.contextFactory();
			await this.context.resume?.();

			return this.context.state !== 'closed';
		}
		catch
		{
			return false;
		}
	}

	/**
	 * Decode one mounted package asset once. Failures remain silent and cached.
	 * @param {*} name Sample name used by play(); converted to a string. A repeated name returns the first load.
	 * @param {string} path Asset path resolved against the declaring package manifest URL.
	 * @returns {Promise<AudioBuffer|null>} Decoded sample, or null when audio is unavailable or decoding fails.
	 */
	async load(name, path)
	{
		name = String(name);

		if(this.samples.has(name)) return this.samples.get(name);

		const pending = (async() => {
			if(!await this.unlock() || !this.context) return null;

			try
			{
				const url = new URL(path, this.packageUrl).href;
				const bytes = this.module.FS.readFile(this.assets.path(url));

				return await this.context.decodeAudioData(bytes.slice().buffer);
			}
			catch
			{
				return null;
			}
		})();

		this.samples.set(name, pending);

		return pending;
	}

	/**
	 * Play a decoded effect through a short-lived gain node.
	 * @param {*} name Name previously passed to load().
	 * @param {{gain?: number}} [options] Positive finite linear gain; defaults to 1.
	 * @returns {Promise<boolean>} True when playback started; false while muted, closed, unloaded, or failing.
	 */
	async play(name, {gain = 1} = {})
	{
		if(this.closed || this.muted || !Number.isFinite(gain) || gain <= 0) return false;

		const sample = await this.samples.get(String(name));

		if(!sample || !await this.unlock() || this.closed || this.muted) return false;

		try
		{
			const source = this.context.createBufferSource();
			const volume = this.context.createGain();
			source.buffer = sample;
			volume.gain.value = gain;
			source.connect(volume).connect(this.context.destination);
			source.start();

			source.onended = () => {
				source.disconnect();
				volume.disconnect();
			};

			return true;
		}
		catch
		{
			return false;
		}
	}

	/**
	 * Change mute state without discarding decoded samples.
	 * @param {boolean} muted Whether playback is suppressed; unmuting also attempts to resume audio.
	 * @returns {void}
	 */
	setMuted(muted)
	{
		this.muted = Boolean(muted);

		if(!this.muted) void this.unlock();
	}

	/**
	 * Close the owned AudioContext and discard all sample promises.
	 * @returns {Promise<void>} Resolves once the context has closed; close failures are ignored.
	 */
	async close()
	{
		if(this.closed) return;

		this.closed = true;
		this.samples.clear();
		const context = this.context;
		this.context = null;

		try { await context?.close?.(); } catch {}
	}
}
