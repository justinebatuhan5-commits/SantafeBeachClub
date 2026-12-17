const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

function processor(sampleRate) {
    let Processor;
    const events = [];
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,
        '../frontend/assets/js/components/voice-playback-worklet.js'), 'utf8'), {
        sampleRate,
        AudioWorkletProcessor: class {
            port = { postMessage: msg => events.push(msg.type) };
        },
        registerProcessor: (_, ctor) => { Processor = ctor; },
    });
    const node = new Processor();
    return {
        events,
        send(type, ms = 0) {
            node.port.onmessage({ data: { type, buffer: new Int16Array(ms * 24).fill(8192).buffer } });
        },
        render(ms) {
            const audio = new Float32Array(Math.round(ms * sampleRate / 1000));
            for (let i = 0; i < audio.length; i += 128) {
                node.process([], [[audio.subarray(i, i + 128)]]);
            }
            return audio;
        },
    };
}

for (const rate of [24000, 44100, 48000]) {
    test('large first packet still builds a time cushion at ' + rate + ' Hz', () => {
        const p = processor(rate);
        p.send('pcm', 240);
        p.render(330);
        p.send('pcm', 240);
        p.render(190);
        p.send('pcm', 120);
        p.send('flush');
        p.render(700);
        assert.deepEqual(p.events, ['playing', 'drained']);
    });

    test('continuous speech despite a late packet at ' + rate + ' Hz', () => {
        const p = processor(rate);
        p.send('pcm', 160);
        p.render(200);
        p.send('pcm', 120);
        p.render(100);
        p.send('pcm', 160);
        p.send('flush');
        const tail = p.render(500);
        assert.deepEqual(p.events, ['playing', 'drained']);
        assert.ok(tail.subarray(0, Math.floor(rate * 0.339)).every(value => value === 0.25));
    });
}

test('short reply flushes and interrupt discards queued speech', () => {
    const p = processor(48000);
    p.send('pcm', 40);
    p.send('flush');
    assert.ok(p.render(50).includes(0.25));
    assert.deepEqual(p.events, ['playing', 'drained']);
    p.send('pcm', 500);
    p.render(20);
    p.send('clear');
    assert.ok(p.render(100).subarray(128).every(value => value === 0));
});

test('fallback keeps a packet arriving 10ms before playback contiguous', () => {
    const source = fs.readFileSync(path.join(__dirname,
        '../frontend/assets/js/components/voice-assistant.js'), 'utf8');
    const sandbox = { window: {}, atob };
    vm.runInNewContext(source.replace('function bootVoiceAssistant() {',
        'window.client = SfbcVoiceAssistant.prototype; return; function bootVoiceAssistant() {'), sandbox);
    const starts = [];
    const client = Object.create(sandbox.window.client);
    client.state = 'speaking';
    client.playbackGain = {};
    client.activeAudioSources = new Set();
    client.nextPlayTime = 0;
    client.playbackCtx = {
        currentTime: 1,
        createBuffer: (_, length, rate) => ({ duration: length / rate, copyToChannel() {} }),
        createBufferSource: () => ({ connect() {}, start(time) { starts.push(time); } }),
    };
    const packet = Buffer.alloc(4800).toString('base64');
    client._enqueuePcm24kAudio(packet);
    client.playbackCtx.currentTime = starts[0] + 0.09;
    client._enqueuePcm24kAudio(packet);
    assert.equal(starts[1], starts[0] + 0.1);
});
