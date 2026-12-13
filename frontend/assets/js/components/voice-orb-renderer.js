/**
 * voice-orb-renderer.js — ChatGPT-Style Sky & Cloud Animated AI Voice Orb
 *
 * Renders a crisp circular sphere inspired by ChatGPT Advanced Voice Mode:
 * vibrant cerulean/sky-blue atmosphere with drifting, billowing white clouds
 * and soft pale-lavender horizon mist that reacts smoothly to live audio.
 * Automatically honors `prefers-reduced-motion: reduce`.
 */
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

            this.phase += dt * (this.reducedMotion ? 0.15 : speed);

            ctx.clearRect(0, 0, size, size);

            const baseRadius = size * 0.34;
            let radius = baseRadius;
            let deformAmp = 0;
            let haloAlpha = 0.18;
            let satDim = 1.0;

            if (this.state === 'idle') {
                radius = baseRadius + (this.reducedMotion ? 0 : Math.sin(this.phase * 1.1) * 1.6);
                haloAlpha = 0.16;
            } else if (this.state === 'connecting') {
                radius = baseRadius + (this.reducedMotion ? 0 : Math.sin(this.phase * 2.2) * 3.0);
                haloAlpha = 0.26 + Math.sin(this.phase * 2.2) * 0.08;
            } else if (this.state === 'listening') {
                const boost = this.smoothLevel * 9.5;
                radius = baseRadius + (this.reducedMotion ? boost * 0.25 : boost + Math.sin(this.phase * 1.8) * 1.5);
                deformAmp = this.reducedMotion ? 0 : (0.6 + this.smoothLevel * 4.0);
                haloAlpha = 0.22 + this.smoothLevel * 0.26;
            } else if (this.state === 'processing') {
                const pulse = Math.sin(this.phase * 2.4);
                radius = baseRadius + (this.reducedMotion ? 0 : pulse * 3.5);
                deformAmp = this.reducedMotion ? 0 : 1.8;
                haloAlpha = 0.28 + pulse * 0.09;
            } else if (this.state === 'speaking') {
                const boost = this.smoothLevel * 12.5;
                radius = baseRadius + (this.reducedMotion ? boost * 0.3 : boost + Math.sin(this.phase * 2.4) * 2.4);
                deformAmp = this.reducedMotion ? 0 : (2.2 + this.smoothLevel * 7.2);
                haloAlpha = 0.28 + this.smoothLevel * 0.32;
            } else if (this.state === 'muted') {
                radius = baseRadius * 0.96;
                haloAlpha = 0.08;
                satDim = 0.45;
            } else if (this.state === 'error') {
                radius = baseRadius * 0.96;
                haloAlpha = 0.22;
            }

            // 1. Subtle soft ChatGPT atmospheric bloom strictly inside canvas bounds (zero square edge clipping)
            const maxSafeHalo = size * 0.47;
            const haloRadius = Math.min(maxSafeHalo, radius * (1.28 + this.smoothLevel * 0.08));
            const halo = ctx.createRadialGradient(cx, cy, radius * 0.72, cx, cy, haloRadius);
            if (this.state === 'error') {
                halo.addColorStop(0, `rgba(239, 68, 68, ${haloAlpha})`);
                halo.addColorStop(0.75, `rgba(239, 68, 68, ${(haloAlpha * 0.18).toFixed(3)})`);
                halo.addColorStop(1, 'rgba(0, 0, 0, 0)');
            } else {
                halo.addColorStop(0, `rgba(96, 165, 250, ${haloAlpha})`);
                halo.addColorStop(0.65, `rgba(147, 197, 253, ${(haloAlpha * 0.25).toFixed(3)})`);
                halo.addColorStop(1, 'rgba(0, 0, 0, 0)');
            }
            ctx.fillStyle = halo;
            ctx.beginPath();
            ctx.arc(cx, cy, haloRadius, 0, Math.PI * 2);
            ctx.fill();

            // 2. Clip to crisp ChatGPT sphere (softly organic contour only when actively speaking/listening)
            ctx.save();
            this._traceOrbPath(ctx, cx, cy, radius, deformAmp);
            ctx.clip();

            // Base vibrant sky-blue atmosphere gradient (cerulean top -> bright sky middle -> soft periwinkle lower sky)
            const skyAngle = -0.35 + Math.sin(this.phase * 0.35) * 0.18;
            const sx0 = cx - Math.sin(skyAngle) * radius;
            const sy0 = cy - Math.cos(skyAngle) * radius;
            const sx1 = cx + Math.sin(skyAngle) * radius;
            const sy1 = cy + Math.cos(skyAngle) * radius;

            const skyGrad = ctx.createLinearGradient(sx0, sy0, sx1, sy1);
            if (this.state === 'error') {
                skyGrad.addColorStop(0, '#991b1b');
                skyGrad.addColorStop(0.55, '#ef4444');
                skyGrad.addColorStop(1, '#fecaca');
            } else if (this.state === 'muted') {
                skyGrad.addColorStop(0, '#334155');
                skyGrad.addColorStop(0.55, '#64748b');
                skyGrad.addColorStop(1, '#cbd5e1');
            } else {
                skyGrad.addColorStop(0, '#2563eb');    // Rich ChatGPT Azure Top
                skyGrad.addColorStop(0.28, '#4f8ef7'); // Luminous Sky Blue
                skyGrad.addColorStop(0.62, '#93c5fd'); // Soft Airy Sky
                skyGrad.addColorStop(0.88, '#c7d2fe'); // Subtle Periwinkle-Lavender Mist
                skyGrad.addColorStop(1, '#dbeafe');    // Bright Horizon Cloud Glow
            }
            ctx.fillStyle = skyGrad;
            ctx.fillRect(cx - radius - 20, cy - radius - 20, (radius + 20) * 2, (radius + 20) * 2);

            // 3. Layered drifting sky patches (deep cobalt pockets near top edge like real clouds against sky)
            if (this.state !== 'error') {
                const drift = this.reducedMotion ? 0.08 : 0.24;
                const bluePockets = [
                    {
                        x: cx - radius * 0.32 + Math.cos(this.phase * 0.6) * radius * drift,
                        y: cy - radius * 0.56 + Math.sin(this.phase * 0.5) * radius * 0.12,
                        r: radius * 0.72,
                        c0: `rgba(29, 78, 216, ${0.65 * satDim})`,
                        c1: 'rgba(37, 99, 235, 0)',
                    },
                    {
                        x: cx + radius * 0.42 + Math.sin(this.phase * 0.52) * radius * drift,
                        y: cy - radius * 0.44 + Math.cos(this.phase * 0.48) * radius * 0.14,
                        r: radius * 0.64,
                        c0: `rgba(59, 130, 246, ${0.58 * satDim})`,
                        c1: 'rgba(59, 130, 246, 0)',
                    },
                ];
                for (const p of bluePockets) {
                    const g = ctx.createRadialGradient(p.x, p.y, 0, p.x, p.y, p.r);
                    g.addColorStop(0, p.c0);
                    g.addColorStop(1, p.c1);
                    ctx.fillStyle = g;
                    ctx.beginPath();
                    ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                    ctx.fill();
                }
            }

            // 4. Signature ChatGPT diagonal billowing white cloud band across center & lower sphere
            const cloudDriftX = this.reducedMotion ? 0 : Math.sin(this.phase * 0.65) * radius * 0.22;
            const cloudDriftY = this.reducedMotion ? 0 : Math.cos(this.phase * 0.55) * radius * 0.12;
            const energy = this.smoothLevel;

            const cloudPuffs = [
                // Main sweeping bright white diagonal cloud band (lower-left -> upper-right)
                {
                    x: cx - radius * 0.42 + cloudDriftX * 0.9,
                    y: cy + radius * 0.22 + cloudDriftY * 0.7,
                    rx: radius * (0.76 + this.smoothBands[0] * 0.18),
                    ry: radius * (0.48 + energy * 0.12),
                    rot: -0.34 + Math.sin(this.phase * 0.4) * 0.08,
                    a: 0.94,
                },
                {
                    x: cx + radius * 0.02 - cloudDriftX * 0.6,
                    y: cy + radius * 0.04 + cloudDriftY * 0.9,
                    rx: radius * (0.86 + this.smoothBands[2] * 0.20),
                    ry: radius * (0.46 + energy * 0.14),
                    rot: -0.30 + Math.cos(this.phase * 0.45) * 0.07,
                    a: 0.96,
                },
                {
                    x: cx + radius * 0.46 + cloudDriftX * 0.75,
                    y: cy - radius * 0.14 - cloudDriftY * 0.8,
                    rx: radius * (0.72 + this.smoothBands[4] * 0.18),
                    ry: radius * (0.44 + energy * 0.12),
                    rot: -0.26 + Math.sin(this.phase * 0.55) * 0.09,
                    a: 0.90,
                },
                // Soft upper wispy cumulus wisps
                {
                    x: cx - radius * 0.18 - cloudDriftX * 0.8,
                    y: cy - radius * 0.24 + cloudDriftY * 0.6,
                    rx: radius * (0.58 + this.smoothBands[1] * 0.15),
                    ry: radius * 0.30,
                    rot: -0.22,
                    a: 0.62,
                },
                // Lower sunlit cloud billow with soft cool-lavender undertone
                {
                    x: cx + radius * 0.18 + cloudDriftX * 0.5,
                    y: cy + radius * 0.44 - cloudDriftY * 0.5,
                    rx: radius * (0.78 + this.smoothBands[3] * 0.16),
                    ry: radius * 0.44,
                    rot: -0.18,
                    a: 0.72,
                    tint: 'rgba(224, 231, 255,',
                },
            ];

            for (const c of cloudPuffs) {
                ctx.save();
                ctx.translate(c.x, c.y);
                ctx.rotate(c.rot);
                ctx.scale(1, c.ry / Math.max(1, c.rx));
                const g = ctx.createRadialGradient(0, 0, 0, 0, 0, c.rx);
                const prefix = c.tint || 'rgba(255, 255, 255,';
                const alpha = c.a * (this.state === 'muted' ? 0.68 : 1);
                g.addColorStop(0, `${prefix} ${alpha.toFixed(3)})`);
                g.addColorStop(0.45, `${prefix} ${(alpha * 0.66).toFixed(3)})`);
                g.addColorStop(0.78, `${prefix} ${(alpha * 0.22).toFixed(3)})`);
                g.addColorStop(1, `${prefix} 0)`);
                ctx.fillStyle = g;
                ctx.beginPath();
                ctx.arc(0, 0, c.rx, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            }

            // 5. Subtle 3D spherical inner shading + crisp edge definition on warm light resort canvas
            const innerShade = ctx.createRadialGradient(
                cx - radius * 0.12,
                cy - radius * 0.12,
                radius * 0.56,
                cx,
                cy,
                radius * 1.04
            );
            innerShade.addColorStop(0, 'rgba(255, 255, 255, 0)');
            innerShade.addColorStop(0.76, 'rgba(37, 99, 235, 0.12)');
            innerShade.addColorStop(1, 'rgba(30, 58, 138, 0.28)');
            ctx.fillStyle = innerShade;
            ctx.fillRect(cx - radius - 10, cy - radius - 10, (radius + 10) * 2, (radius + 10) * 2);

            ctx.restore();

            // Delicate outer rim so bright white lower clouds stay crisp against warm cream sand
            ctx.save();
            this._traceOrbPath(ctx, cx, cy, radius, deformAmp);
            ctx.strokeStyle = this.state === 'error'
                ? 'rgba(220, 38, 38, 0.28)'
                : (this.state === 'muted' ? 'rgba(100, 116, 139, 0.28)' : 'rgba(59, 130, 246, 0.22)');
            ctx.lineWidth = 1;
            ctx.stroke();
            ctx.restore();

            // 6. Update subtle minimalist wave bars
            this._updateWaveBars();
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
