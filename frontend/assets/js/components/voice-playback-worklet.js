/**
 * voice-playback-worklet.js — Gapless 24kHz Streaming Audio Playback Worklet
 *
 * Plays Gemini Live API 24kHz mono 16-bit PCM directly on the browser's
 * real-time audio rendering thread with:
 *  - Smooth linear-interpolation resampling (24kHz -> hardware native sampleRate)
 *  - 240ms startup buffer with additional headroom after a streaming gap
 *  - Seamless cross-chunk interpolation & micro-fades (zero clicks or pops)
 *  - Instant <1ms buffer clear on barge-in interruption
 */
class SfbcPcmPlaybackProcessor extends AudioWorkletProcessor {
    constructor(options) {
        super();
        const opts = (options && options.processorOptions) || {};
        this.inputRate = Number(opts.inputSampleRate) || 24000;
        this.step = this.inputRate / sampleRate; // e.g. 24000 / 48000 = 0.5
        this.startupSamples = Math.round(this.inputRate * (Number(opts.prebufferSeconds) || 0.24));
        this.prebufferSamples = this.startupSamples;
        this.waitedFrames = 0;

        this.queue = [];
        this.headChunk = null;
        this.headPos = 0; // fractional sample index inside headChunk
        this.queuedSamples = 0;

        this.isPlaying = false;
        this.flushing = false;
        this.lastSample = 0;
        this.fadeSamplesRemaining = 0;
        this.fadeTotalSamples = Math.max(16, Math.round(sampleRate * 0.003)); // ~3ms anti-click fade-in

        this.port.onmessage = (event) => {
            const msg = event.data || {};
            if (msg.type === 'pcm' && msg.buffer) {
                const int16 = new Int16Array(msg.buffer);
                if (int16.length === 0) return;
                const float32 = new Float32Array(int16.length);
                for (let i = 0; i < int16.length; i++) {
                    float32[i] = int16[i] / 32768;
                }
                this.queue.push(float32);
                this.queuedSamples += float32.length;
                if (!this.headChunk) {
                    this.headChunk = this.queue.shift();
                    this.headPos = 0;
                }
            } else if (msg.type === 'flush') {
                this.prebufferSamples = this.startupSamples;
                // Model finished turn: play any remaining short tail even if below prebuffer threshold
                this.flushing = true;
            } else if (msg.type === 'clear') {
                this.waitedFrames = 0;
                this.prebufferSamples = this.startupSamples;
                this.queue.length = 0;
                this.headChunk = null;
                this.headPos = 0;
                this.queuedSamples = 0;
                this.isPlaying = false;
                this.flushing = false;
            }
        };
    }

    _readSampleAtOffset(idx) {
        if (!this.headChunk) return 0;
        if (idx < this.headChunk.length) {
            return this.headChunk[idx];
        }
        const overflow = idx - this.headChunk.length;
        if (this.queue.length > 0 && overflow < this.queue[0].length) {
            return this.queue[0][overflow];
        }
        return this.headChunk[this.headChunk.length - 1] || 0;
    }

    _advanceHead(wholeSamples) {
        if (wholeSamples <= 0 || !this.headChunk) return;
        this.queuedSamples = Math.max(0, this.queuedSamples - wholeSamples);
        let remaining = wholeSamples;
        while (remaining > 0 && this.headChunk) {
            const avail = this.headChunk.length - Math.floor(this.headPos);
            if (remaining < avail) {
                this.headPos += remaining;
                remaining = 0;
            } else {
                const frac = this.headPos - Math.floor(this.headPos);
                remaining -= avail;
                this.headChunk = this.queue.length > 0 ? this.queue.shift() : null;
                this.headPos = this.headChunk ? frac : 0;
            }
        }
    }

    process(_inputs, outputs) {
        const output = outputs && outputs[0];
        if (!output || !output[0]) {
            return true;
        }
        const out = output[0];
        const outLen = out.length;

        // Wait until jitter cushion fills (or flush arrives for short replies)
        if (!this.isPlaying) {
            // A single large packet can meet the sample threshold immediately,
            // leaving no time cushion if the next packet arrives late.
            const ready = this.queuedSamples >= this.prebufferSamples &&
                (this.queue.length > 0 || this.waitedFrames * this.step >= this.prebufferSamples);
            if (ready || (this.flushing && this.queuedSamples > 0)) {
                this.waitedFrames = 0;
                this.isPlaying = true;
                this.fadeSamplesRemaining = this.fadeTotalSamples;
                this.port.postMessage({ type: 'playing' });
            } else {
                if (this.queuedSamples > 0) this.waitedFrames += outLen;
                // Smoothly decay any residual lastSample to zero (anti-click on clear/idle)
                for (let i = 0; i < outLen; i++) {
                    this.lastSample *= 0.85;
                    if (Math.abs(this.lastSample) < 1e-5) this.lastSample = 0;
                    out[i] = this.lastSample;
                }
                if (this.flushing && this.queuedSamples === 0) {
                    this.flushing = false;
                    this.port.postMessage({ type: 'drained' });
                }
                return true;
            }
        }

        let drainedDuringBlock = false;

        for (let i = 0; i < outLen; i++) {
            if (!this.headChunk || this.queuedSamples <= 0) {
                // Smooth micro-decay on underrun or end of turn to eliminate clicks
                this.lastSample *= 0.85;
                if (Math.abs(this.lastSample) < 1e-5) this.lastSample = 0;
                out[i] = this.lastSample;
                drainedDuringBlock = true;
                continue;
            }

            const idx = Math.floor(this.headPos);
            const frac = this.headPos - idx;
            const s0 = this._readSampleAtOffset(idx);
            const s1 = this._readSampleAtOffset(idx + 1);
            let sample = s0 + (s1 - s0) * frac;

            if (this.fadeSamplesRemaining > 0) {
                const progress = 1 - (this.fadeSamplesRemaining / this.fadeTotalSamples);
                sample *= progress;
                this.fadeSamplesRemaining--;
            }

            out[i] = sample;
            this.lastSample = sample;

            // Advance fractional source read cursor seamlessly across chunk boundaries
            const nextPos = this.headPos + this.step;
            const wholeStep = Math.floor(nextPos) - idx;
            if (wholeStep > 0) {
                this.headPos = nextPos - wholeStep;
                this._advanceHead(wholeStep);
            } else {
                this.headPos = nextPos;
            }
        }

        // Copy mono output cleanly to any additional stereo channels
        for (let ch = 1; ch < output.length; ch++) {
            output[ch].set(out);
        }

        if (drainedDuringBlock && this.queuedSamples <= 0) {
            this.isPlaying = false;
            if (this.flushing) {
                this.flushing = false;
                this.port.postMessage({ type: 'drained' });
            } else {
                // Hold an extra 80ms for the remainder of this turn.
                this.prebufferSamples = this.startupSamples + Math.round(this.inputRate * 0.08);
                this.port.postMessage({ type: 'underrun' });
            }
        }

        return true;
    }
}

registerProcessor('sfbc-pcm-playback-processor', SfbcPcmPlaybackProcessor);
