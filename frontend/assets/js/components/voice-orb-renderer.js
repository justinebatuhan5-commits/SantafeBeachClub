/** Silk Flow voice orb. Ribbon motion follows the voice session and audio level. */
(function () {
    'use strict';

    class SfbcVoiceOrb {
        constructor(canvas, waveBarsContainer) {
            this.canvas = canvas;
            this.ctx = canvas ? canvas.getContext('2d') : null;
            this.waveBars = waveBarsContainer
                ? Array.from(waveBarsContainer.querySelectorAll('.sfbc-wave-bar'))
                : [];

            this.state = 'idle'; // idle | connecting | listening | processing | speaking | muted | error
            this.targetLevel = 0;
            this.smoothLevel = 0;
            this.bands = [0, 0, 0, 0, 0];
            this.smoothBands = [0, 0, 0, 0, 0];

            this.rafId = null;
            this.running = false;
            this.phase = 0;
            this.lastTime = 0;
            this.size = 160;

            this.reducedMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
            this.reducedMotion = this.reducedMotionQuery.matches;
            this._onMotionChange = (e) => {
                this.reducedMotion = Boolean(e.matches);
            };
            if (typeof this.reducedMotionQuery.addEventListener === 'function') {
                this.reducedMotionQuery.addEventListener('change', this._onMotionChange);
            }

            this.resize();
        }

        resize() {
            if (!this.canvas || !this.ctx) return;
            const rect = this.canvas.getBoundingClientRect();
            const cssSize = Math.max(120, Math.min(280, Math.round(rect.width || 168)));
            const dpr = Math.min(window.devicePixelRatio || 1, 2);
            this.size = cssSize;
            this.canvas.width = Math.round(cssSize * dpr);
            this.canvas.height = Math.round(cssSize * dpr);
            this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        setState(nextState) {
            this.state = nextState || 'idle';
            if (this.state === 'idle' || this.state === 'muted' || this.state === 'error') {
                this.targetLevel = 0;
                this.bands = [0, 0, 0, 0, 0];
            }
        }

        setAudioMetrics(level, bands) {
            const clamped = Math.max(0, Math.min(1, Number(level) || 0));
            this.targetLevel = clamped;
            if (Array.isArray(bands) && bands.length >= 5) {
                for (let i = 0; i < 5; i++) {
                    this.bands[i] = Math.max(0, Math.min(1, Number(bands[i]) || 0));
                }
            } else {
                for (let i = 0; i < 5; i++) {
                    const weight = 0.65 + 0.35 * Math.sin(this.phase * 2.2 + i * 1.15);
                    this.bands[i] = Math.min(1, clamped * weight);
                }
            }
        }

        start() {
            if (this.running || !this.ctx) return;
            this.running = true;
            this.resize();
            this.lastTime = performance.now();
            const tick = (now) => {
                if (!this.running) return;
                const dt = Math.min(0.05, Math.max(0.004, (now - this.lastTime) / 1000));
                this.lastTime = now;
                this._render(dt);
                this.rafId = requestAnimationFrame(tick);
            };
            this.rafId = requestAnimationFrame(tick);
        }

        stop() {
            this.running = false;
            if (this.rafId !== null) {
                cancelAnimationFrame(this.rafId);
                this.rafId = null;
            }
            this._resetWaveBars();
        }

        _resetWaveBars() {
            for (let i = 0; i < this.waveBars.length; i++) {
                this.waveBars[i].style.transform = 'scaleY(0.24)';
                this.waveBars[i].style.opacity = '0.28';
            }
        }

        _render(dt) {
            const ctx = this.ctx;
            const size = this.size;
            const cx = size / 2;
            const cy = size / 2;

            // Smooth level interpolation
            const attack = this.targetLevel > this.smoothLevel ? 0.24 : 0.10;
            this.smoothLevel += (this.targetLevel - this.smoothLevel) * attack;
            for (let i = 0; i < 5; i++) {
                const a = this.bands[i] > this.smoothBands[i] ? 0.25 : 0.11;
                this.smoothBands[i] += (this.bands[i] - this.smoothBands[i]) * a;
            }

            // State-driven fluid motion speed
            let speed = 0.55;
            if (this.state === 'connecting') speed = 1.25;
            else if (this.state === 'listening') speed = 0.85 + this.smoothLevel * 1.35;
            else if (this.state === 'processing') speed = 1.65;
            else if (this.state === 'speaking') speed = 1.35 + this.smoothLevel * 2.0;
            else if (this.state === 'muted') speed = 0.2;

            this.phase += dt * (this.reducedMotion ? 0 : speed);

            ctx.clearRect(0, 0, size, size);

            const baseRadius = size * 0.34;
            let radius = baseRadius;
            let deformAmp = 0;
            let haloAlpha = 0.18;

            if (this.state === 'idle') {
                radius = baseRadius + (this.reducedMotion ? 0 : Math.sin(this.phase * 1.1) * 1.6);
                haloAlpha = 0.16;
            } else if (this.state === 'connecting') {
                radius = baseRadius + (this.reducedMotion ? 0 : Math.sin(this.phase * 2.2) * 3.0);
                haloAlpha = 0.26 + Math.sin(this.phase * 2.2) * 0.08;
            } else if (this.state === 'listening') {
                const boost = this.smoothLevel * 9.5;
                radius = baseRadius + (this.reducedMotion ? boost * 0.25 : boost + Math.sin(this.phase * 1.8) * 1.5);
                deformAmp = this.reducedMotion ? 0 : (0.4 + this.smoothLevel * 2.0);
                haloAlpha = 0.22 + this.smoothLevel * 0.26;
            } else if (this.state === 'processing') {
                const pulse = Math.sin(this.phase * 2.4);
                radius = baseRadius + (this.reducedMotion ? 0 : pulse * 3.5);
                deformAmp = this.reducedMotion ? 0 : 1.8;
                haloAlpha = 0.28 + pulse * 0.09;
            } else if (this.state === 'speaking') {
                const boost = this.smoothLevel * 12.5;
                radius = baseRadius + (this.reducedMotion ? boost * 0.3 : boost + Math.sin(this.phase * 2.4) * 2.4);
                deformAmp = this.reducedMotion ? 0 : (0.8 + this.smoothLevel * 2.8);
                haloAlpha = 0.28 + this.smoothLevel * 0.32;
            } else if (this.state === 'muted') {
                radius = baseRadius * 0.96;
                haloAlpha = 0.08;
            } else if (this.state === 'error') {
                radius = baseRadius * 0.96;
                haloAlpha = 0.22;
            }

            // Keep the bloom inside the canvas.
            const maxSafeHalo = size * 0.47;
            const haloRadius = Math.min(maxSafeHalo, radius * (1.28 + this.smoothLevel * 0.08));
            const halo = ctx.createRadialGradient(cx, cy, radius * 0.72, cx, cy, haloRadius);
            if (this.state === 'error') {
                halo.addColorStop(0, `rgba(239, 68, 68, ${haloAlpha})`);
                halo.addColorStop(0.75, `rgba(239, 68, 68, ${(haloAlpha * 0.18).toFixed(3)})`);
                halo.addColorStop(1, 'rgba(239, 68, 68, 0)');
            } else {
                halo.addColorStop(0, `rgba(96, 165, 250, ${haloAlpha})`);
                halo.addColorStop(0.65, `rgba(147, 197, 253, ${(haloAlpha * 0.25).toFixed(3)})`);
                halo.addColorStop(1, 'rgba(147, 197, 253, 0)');
            }
            ctx.fillStyle = halo;
            ctx.beginPath();
            ctx.arc(cx, cy, haloRadius, 0, Math.PI * 2);
            ctx.fill();

            ctx.save();
            this._traceOrbPath(ctx, cx, cy, radius, deformAmp);
            ctx.clip();
            ctx.translate(cx, cy);
            ctx.scale(radius / 100, radius / 100);
            this._drawSilk(ctx);
            ctx.restore();
            this._updateWaveBars();
        }

        _drawSilk(ctx) {
            // Design coordinates span -100 to 100. Extend the fabric past the
            // silhouette so audio-driven changes never expose the background.
            const colors = this.state === 'muted'
                ? ['#354660', '#768da9', '#c7d6e4']
                : this.state === 'error'
                    ? ['#a31336', '#ef525c', '#ffc0b1']
                    : ['#005abc', '#13c5ca', '#aff6ef'];
            const [deep, blue, light] = colors;
            const phase = this.phase;
            const lift = Math.sin(phase) * 10;
            const sweep = Math.sin(phase * 0.73) * 13;
            const shine = Math.sin(phase * 1.3) * 16;

            function paint(gradient, stops) {
                for (const [offset, color] of stops) gradient.addColorStop(offset, color);
                ctx.fillStyle = gradient;
                ctx.fill();
            }

            ctx.rotate(0.16 * Math.sin(phase * 0.52));
            ctx.beginPath();
            ctx.rect(-135, -135, 270, 270);
            paint(ctx.createLinearGradient(-92, 70, 68, -90), [
                [0, light], [0.23, blue], [0.48, deep], [0.72, blue], [1, deep]
            ]);

            // Far fold curls up from the bottom and passes behind the crossing.
            ctx.beginPath();
            ctx.moveTo(-16, 128);
            ctx.bezierCurveTo(60, 54, -23, 19, 52, -48);
            ctx.bezierCurveTo(15, 47, 94 + sweep, 37, 114, 88);
            ctx.lineTo(65, 132);
            ctx.closePath();
            paint(ctx.createLinearGradient(-4, 74, 86, 37), [
                [0, deep], [0.28, blue], [0.48, light], [0.56, '#eff9ff'], [0.78, blue], [1, deep]
            ]);

            // Rising ribbon, shaded where the foreground silk overlaps it.
            ctx.beginPath();
            ctx.moveTo(-119, 106);
            ctx.bezierCurveTo(-90, -33 + lift, 14 + sweep, 32, 25 + sweep, -55);
            ctx.bezierCurveTo(53 + sweep, 40, -62, 31 + lift, -20, 124);
            ctx.closePath();
            paint(ctx.createRadialGradient(-42 + shine, 34, 0, -42, 34, 88), [
                [0, '#fff'], [0.23, '#f2faff'], [0.49, light], [0.77, blue], [1, deep]
            ]);
            ctx.strokeStyle = 'rgba(255,255,255,0.48)';
            ctx.lineWidth = 1;
            ctx.stroke();

            // The near ribbon turns over at the right edge.
            ctx.beginPath();
            ctx.moveTo(-65, -124);
            ctx.bezierCurveTo(-91, 14 + lift, 85 + sweep, -63, 62, 93);
            ctx.bezierCurveTo(146, -53, -11 + sweep, -55 + lift, -35, -126);
            ctx.closePath();
            paint(ctx.createLinearGradient(-18 + shine, 2, 27 + shine, -78), [
                [0, light], [0.15, '#fff'], [0.3, '#ecf7ff'], [0.52, light],
                [0.78, blue], [0.94, light], [1, '#f5fbff']
            ]);
            ctx.stroke();

            // A tapered highlight follows the lower seam.
            ctx.beginPath();
            ctx.moveTo(-67, -88);
            ctx.bezierCurveTo(-57, -16 + lift, 32 + sweep, -30, 58, 34);
            ctx.bezierCurveTo(31 + sweep, -39, -52, -20 + lift, -67, -88);
            paint(ctx.createLinearGradient(-67, -88, 58, 34), [
                [0, '#ffffff00'], [0.56, '#ffffffed'], [1, '#ffffff00']
            ]);

            ctx.beginPath();
            ctx.rect(-135, -135, 270, 270);
            paint(ctx.createRadialGradient(0, 0, 56, 0, 0, 104), [
                [0, light + '00'], [0.72, light + '33'], [1, blue + '88']
            ]);
        }

        _traceOrbPath(ctx, cx, cy, radius, deformAmp) {
            if (deformAmp <= 0.15) {
                ctx.beginPath();
                ctx.arc(cx, cy, radius, 0, Math.PI * 2);
                ctx.closePath();
                return;
            }

            const points = 72;
            ctx.beginPath();
            for (let i = 0; i <= points; i++) {
                const theta = (i / points) * Math.PI * 2;
                const w1 = Math.sin(theta * 3 + this.phase * 2.2) * (0.45 + this.smoothBands[1] * 0.55);
                const w2 = Math.cos(theta * 5 - this.phase * 1.8) * (0.35 + this.smoothBands[3] * 0.65);
                const w3 = Math.sin(theta * 2 + this.phase * 1.2) * 0.3;
                const r = radius + (w1 + w2 * 0.55 + w3 * 0.35) * deformAmp;
                const x = cx + Math.cos(theta) * r;
                const y = cy + Math.sin(theta) * r;
                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            }
            ctx.closePath();
        }

        _updateWaveBars() {
            if (!this.waveBars.length) return;
            const active = this.state === 'speaking' || this.state === 'listening' || this.state === 'processing';
            for (let i = 0; i < this.waveBars.length; i++) {
                let scale = 0.22;
                let opacity = 0.24;
                if (active) {
                    if (this.state === 'processing') {
                        scale = this.reducedMotion ? 0.4 : (0.28 + 0.34 * Math.abs(Math.sin(this.phase * 2.4 + i * 0.65)));
                        opacity = 0.72;
                    } else {
                        const band = this.smoothBands[i % this.smoothBands.length];
                        const shimmer = this.reducedMotion ? 0 : Math.abs(Math.sin(this.phase * 2.8 + i * 0.85)) * 0.12;
                        scale = Math.min(1, 0.22 + band * 0.82 + shimmer);
                        opacity = 0.45 + band * 0.55;
                    }
                }
                this.waveBars[i].style.transform = `scaleY(${scale.toFixed(3)})`;
                this.waveBars[i].style.opacity = opacity.toFixed(2);
            }
        }
    }

    window.SfbcVoiceOrb = SfbcVoiceOrb;
})();
