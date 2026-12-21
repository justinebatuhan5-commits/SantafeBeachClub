/**
 * voice-audio-worklet.js — Same-Origin AudioWorkletProcessor for Gemini Live API
 *
 * Captures mono microphone Float32 audio on the audio rendering thread,
 * downsamples cleanly to 16,000 Hz 16-bit signed little-endian PCM
 * (`audio/pcm;rate=16000`), computes RMS loudness for orb reactivity,
 * and posts ~100ms (1,600-sample) transferable ArrayBuffer frames.
 */
class SfbcPcmCaptureProcessor extends AudioWorkletProcessor {
    constructor(options) {
        super();
        const opts = (options && options.processorOptions) || {};
        this.targetRate = Number(opts.targetSampleRate) || 16000;
        this.chunkSamples = Number(opts.chunkSamples) || 1600; // 100ms at 16kHz
        this.muted = false;

        this.ratio = sampleRate / this.targetRate;
        this.resamplePos = 0;
        this.outBuffer = new Int16Array(this.chunkSamples);
        this.outIndex = 0;
        this.rmsAcc = 0;
        this.rmsCount = 0;

        this.port.onmessage = (event) => {
            const msg = event.data || {};
            if (msg.type === 'mute') {
                this.muted = Boolean(msg.value !== undefined ? msg.value : msg.muted);
                if (this.muted) {
                    this.outIndex = 0;
                    this.rmsAcc = 0;
                    this.rmsCount = 0;
                }
            }
        };
    }

    process(inputs) {
        const input = inputs && inputs[0];
        if (!input || !input[0] || input[0].length === 0) {
            return true;
        }

        if (this.muted) {
            return true;
        }

        const channel = input[0];
        const len = channel.length;

        // Accumulate input RMS for smooth visual reactivity
        for (let i = 0; i < len; i++) {
            const s = channel[i];
            this.rmsAcc += s * s;
        }
        this.rmsCount += len;

        // Downsample / resample to 16kHz mono Int16 PCM
        if (Math.abs(this.ratio - 1) < 0.001) {
            for (let i = 0; i < len; i++) {
                this._pushSample(channel[i]);
            }
        } else {
            let pos = this.resamplePos;
            while (pos < len) {
                const idx = Math.floor(pos);
                const frac = pos - idx;
                const s0 = channel[idx] || 0;
                const s1 = idx + 1 < len ? channel[idx + 1] : s0;
                const interp = s0 + (s1 - s0) * frac;
                this._pushSample(interp);
                pos += this.ratio;
            }
            this.resamplePos = pos - len;
        }

        return true;
    }

    _pushSample(sample) {
        const clamped = sample < -1 ? -1 : (sample > 1 ? 1 : sample);
        this.outBuffer[this.outIndex++] = clamped < 0 ? (clamped * 0x8000) : (clamped * 0x7FFF);

        if (this.outIndex >= this.chunkSamples) {
            const rms = this.rmsCount > 0 ? Math.sqrt(this.rmsAcc / this.rmsCount) : 0;
            const transfer = this.outBuffer.buffer;
            this.port.postMessage(
                {
                    type: 'pcm',
                    pcmBuffer: transfer,
                    rms: Math.min(1, rms * 3.2),
                },
                [transfer]
            );
            this.outBuffer = new Int16Array(this.chunkSamples);
            this.outIndex = 0;
            this.rmsAcc = 0;
            this.rmsCount = 0;
        }
    }
}

registerProcessor('sfbc-pcm-capture-processor', SfbcPcmCaptureProcessor);
