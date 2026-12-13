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
        constructor(canvas, waveBarsContainer, runnerCanvas) {
            this.canvas = canvas;
            this.ctx = canvas ? canvas.getContext('2d') : null;
            this.runnerCanvas = runnerCanvas || null;
            this.runnerCtx = runnerCanvas ? runnerCanvas.getContext('2d') : null;
            this.runnerW = 360;
            this.runnerH = 56;
            this.runnerX = 60;
            this.runCycle = 0;
            this.dustPuffs = [];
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

            if (this.runnerCanvas && this.runnerCtx) {
                const rRect = this.runnerCanvas.getBoundingClientRect();
                const rw = Math.max(220, Math.min(600, Math.round(rRect.width || 360)));
                const rh = Math.max(44, Math.min(72, Math.round(rRect.height || 56)));
                this.runnerW = rw;
                this.runnerH = rh;
                this.runnerCanvas.width = Math.round(rw * dpr);
                this.runnerCanvas.height = Math.round(rh * dpr);
                this.runnerCtx.setTransform(dpr, 0, 0, dpr, 0, 0);
            }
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

            // 7. Render playful running stickman along Santa Fe shoreline
            this._renderStickmanRunner(dt);
        }

        _renderStickmanRunner(dt) {
            const ctx = this.runnerCtx;
            if (!ctx) return;

            const w = this.runnerW;
            const h = this.runnerH;
            const groundY = h - 10;

            ctx.clearRect(-2, -2, w + 4, h + 4);

            // Subtle coastal sand horizon line with soft edge fade
            const lineGrad = ctx.createLinearGradient(0, groundY, w, groundY);
            lineGrad.addColorStop(0, 'rgba(132, 86, 60, 0)');
            lineGrad.addColorStop(0.12, 'rgba(132, 86, 60, 0.24)');
            lineGrad.addColorStop(0.88, 'rgba(132, 86, 60, 0.24)');
            lineGrad.addColorStop(1, 'rgba(132, 86, 60, 0)');
            ctx.strokeStyle = lineGrad;
            ctx.lineWidth = 1.4;
            ctx.beginPath();
            ctx.moveTo(0, groundY);
            ctx.lineTo(w, groundY);
            ctx.stroke();

            // Tiny minimalist coastal palm silhouettes at left & right edges
            this._drawMiniPalm(ctx, 22, groundY, 0.85, 1);
            this._drawMiniPalm(ctx, w - 22, groundY, 0.78, -1);

            // State-reactive running speed & stride energy
            let speedPx = 46;     // px/sec
            let strideHz = 7.4;   // rad/sec
            let lean = 0.22;
            let showSpeedLines = false;

            if (this.state === 'processing' || this.state === 'connecting') {
                speedPx = 94;
                strideHz = 13.5;
                lean = 0.36;
                showSpeedLines = true;
            } else if (this.state === 'speaking') {
                speedPx = 64 + this.smoothLevel * 38;
                strideHz = 9.5 + this.smoothLevel * 4.5;
                lean = 0.27;
            } else if (this.state === 'listening') {
                speedPx = 56 + this.smoothLevel * 28;
                strideHz = 8.4 + this.smoothLevel * 3.2;
                lean = 0.24;
            } else if (this.state === 'muted') {
                speedPx = 22;
                strideHz = 4.2;
                lean = 0.1;
            }

            if (this.reducedMotion) {
                this.runnerX = w * 0.5;
                this.runCycle = 0.85;
            } else {
                this.runnerX += speedPx * dt;
                this.runCycle += strideHz * dt;
                if (this.runnerX > w + 24) {
                    this.runnerX = -24;
                }
                // Spawn tiny kicking sand dust puffs when foot strikes ground
                if (Math.random() < dt * (showSpeedLines ? 12 : 6)) {
                    this.dustPuffs.push({
                        x: this.runnerX - 7,
                        y: groundY - 2 - Math.random() * 2,
                        vx: -14 - Math.random() * 18,
                        vy: -6 - Math.random() * 10,
                        r: 1.4 + Math.random() * 1.6,
                        life: 1.0,
                    });
                    if (this.dustPuffs.length > 14) {
                        this.dustPuffs.shift();
                    }
                }
            }

            // Update & render sand dust puffs
            for (let i = this.dustPuffs.length - 1; i >= 0; i--) {
                const p = this.dustPuffs[i];
                p.x += p.vx * dt;
                p.y += p.vy * dt;
                p.r += 2.6 * dt;
                p.life -= dt * 2.1;
                if (p.life <= 0) {
                    this.dustPuffs.splice(i, 1);
                    continue;
                }
                ctx.fillStyle = `rgba(132, 86, 60, ${(p.life * 0.28).toFixed(3)})`;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fill();
            }

            // Soft edge alpha fade so the runner glides smoothly on/off the track
            let edgeAlpha = 1;
            const margin = 34;
            if (this.runnerX < margin) {
                edgeAlpha = Math.max(0, (this.runnerX + 18) / (margin + 18));
            } else if (this.runnerX > w - margin) {
                edgeAlpha = Math.max(0, (w + 18 - this.runnerX) / (margin + 18));
            }
            if (edgeAlpha <= 0.01) return;

            ctx.save();
            ctx.globalAlpha = edgeAlpha;

            const x = this.runnerX;
            const c = this.runCycle;
            const bounce = Math.abs(Math.sin(c)) * 3.4;
            const hipY = groundY - 15.5 - bounce;

            // Subtle ground shadow beneath runner
            const shadowW = Math.max(6, 11 - bounce * 0.9);
            ctx.fillStyle = 'rgba(74, 44, 29, 0.16)';
            ctx.beginPath();
            ctx.ellipse(x, groundY + 0.5, shadowW, 2, 0, 0, Math.PI * 2);
            ctx.fill();

            // Speed lines behind runner while thinking/sprinting
            if (showSpeedLines && !this.reducedMotion) {
                ctx.strokeStyle = 'rgba(132, 86, 60, 0.34)';
                ctx.lineWidth = 1.2;
                ctx.lineCap = 'round';
                for (let s = 0; s < 3; s++) {
                    const ly = hipY - 10 + s * 6;
                    const len = 8 + ((s * 5 + Math.floor(c * 4)) % 8);
                    ctx.beginPath();
                    ctx.moveTo(x - 14 - s * 2, ly);
                    ctx.lineTo(x - 14 - s * 2 - len, ly);
                    ctx.stroke();
                }
            }

            // Torso & head coordinates with natural forward running lean
            const torsoLen = 12.5;
            const shX = x + Math.sin(lean) * torsoLen;
            const shY = hipY - Math.cos(lean) * torsoLen;
            const headR = 4.2;
            const headX = shX + Math.sin(lean) * (headR + 1.8);
            const headY = shY - Math.cos(lean) * (headR + 1.8);

            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';

            // Helper for 2-segment limb (back limb slightly softer bronze, front limb rich espresso)
            const drawLeg = (phaseOffset, strokeColor, lineWidth) => {
                const thighAng = Math.sin(c + phaseOffset) * 0.85 + 0.12;
                const kneeBend = Math.max(0.15, (Math.cos(c + phaseOffset - 0.5) + 0.75) * 0.85);
                const shinAng = thighAng - kneeBend;
                const thighLen = 8.4;
                const shinLen = 8.0;

                const kneeX = x + Math.sin(thighAng) * thighLen;
                const kneeY = hipY + Math.cos(thighAng) * thighLen;
                const footX = kneeX + Math.sin(shinAng) * shinLen;
                const footY = Math.min(groundY, kneeY + Math.cos(shinAng) * shinLen);

                ctx.strokeStyle = strokeColor;
                ctx.lineWidth = lineWidth;
                ctx.beginPath();
                ctx.moveTo(x, hipY);
                ctx.lineTo(kneeX, kneeY);
                ctx.lineTo(footX, footY);
                // Small forward foot stroke
                ctx.lineTo(footX + 2.4, footY - 0.4);
                ctx.stroke();
            };

            const drawArm = (phaseOffset, strokeColor, lineWidth) => {
                const upperAng = Math.sin(c + phaseOffset) * 0.82 - 0.08;
                const foreAng = upperAng + 0.95 + Math.sin(c + phaseOffset) * 0.25;
                const upperLen = 6.8;
                const foreLen = 6.2;

                const elbowX = shX + Math.sin(upperAng) * upperLen;
                const elbowY = shY + Math.cos(upperAng) * upperLen;
                const handX = elbowX + Math.sin(foreAng) * foreLen;
                const handY = elbowY + Math.cos(foreAng) * foreLen;

                ctx.strokeStyle = strokeColor;
                ctx.lineWidth = lineWidth;
                ctx.beginPath();
                ctx.moveTo(shX, shY);
                ctx.lineTo(elbowX, elbowY);
                ctx.lineTo(handX, handY);
                ctx.stroke();
            };

            // Back arm & back leg (warm bronze for clean depth separation)
            drawArm(0, '#9A6C50', 2.0);
            drawLeg(Math.PI, '#9A6C50', 2.2);

            // Flowing Santa Fe bronze headband tail behind head
            const ribbonWave = Math.sin(c * 1.4) * 2.2;
            ctx.strokeStyle = '#C87D4B';
            ctx.lineWidth = 1.6;
            ctx.beginPath();
            ctx.moveTo(headX - headR * 0.8, headY - 0.6);
            ctx.quadraticCurveTo(headX - 8, headY - 1.5 + ribbonWave * 0.5, headX - 13, headY + ribbonWave);
            ctx.stroke();

            // Torso
            ctx.strokeStyle = '#4A2C1D';
            ctx.lineWidth = 2.4;
            ctx.beginPath();
            ctx.moveTo(x, hipY);
            ctx.lineTo(shX, shY);
            ctx.stroke();

            // Head
            ctx.fillStyle = '#4A2C1D';
            ctx.beginPath();
            ctx.arc(headX, headY, headR, 0, Math.PI * 2);
            ctx.fill();

            // Front leg & front arm (rich espresso)
            drawLeg(0, '#4A2C1D', 2.3);
            drawArm(Math.PI, '#4A2C1D', 2.1);

            ctx.restore();
        }

        _drawMiniPalm(ctx, baseX, groundY, scale, dir) {
            ctx.save();
            ctx.translate(baseX, groundY);
            ctx.scale(scale * dir, scale);
            ctx.strokeStyle = 'rgba(132, 86, 60, 0.28)';
            ctx.lineCap = 'round';
            ctx.lineWidth = 1.8;
            ctx.beginPath();
            ctx.moveTo(0, 0);
            ctx.quadraticCurveTo(4, -12, 7, -23);
            ctx.stroke();

            // Fronds swaying gently with phase
            const sway = this.reducedMotion ? 0 : Math.sin(this.phase * 1.1) * 1.4;
            ctx.lineWidth = 1.3;
            const fronds = [
                [-8, -4 + sway],
                [-5, -9 + sway * 0.6],
                [5, -9 - sway * 0.5],
                [10, -3 - sway],
                [7, 3 - sway * 0.4],
            ];
            for (const [fx, fy] of fronds) {
                ctx.beginPath();
                ctx.moveTo(7, -23);
                ctx.quadraticCurveTo(7 + fx * 0.55, -23 + fy * 0.4 - 2.5, 7 + fx, -23 + fy);
                ctx.stroke();
            }
            ctx.restore();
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
