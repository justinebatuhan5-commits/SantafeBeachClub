/**
 * voice-assistant.js — ChatGPT-Style Real-Time Multilingual AI Voice Client
 *
 * Powered by Google Gemini Live API (`gemini-4-live` via server-minted ephemeral tokens).
 * Features:
 *  - Secure ephemeral token provisioning (GEMINI_API_KEY never touches the browser)
 *  - Bidirectional WebSocket audio (16kHz PCM mic capture via AudioWorklet + 24kHz gapless Web Audio playback)
 *  - Natural real-time interruption (barge-in) + tap-to-interrupt
 *  - Live MySQL resort tool calling (availability, pricing, cancellation, promos, rooms, OTP booking status)
 *  - Multilingual auto-detect & manual language selection synced with Text Mode
 *  - Live captions & transcript syncing with Text Mode and Admin Chatbot Dashboard
 *  - Full playback controls (volume, speaker mute, pause/resume audio), mic mute/unmute, 120s inactivity handling, and clean teardown
 */
(function () {
    'use strict';

    const cfg = window.SFBC_CHATBOT_CONFIG || {};
    const CSRF_TOKEN = cfg.csrfToken || '';
    const VOICE_DRIVER = cfg.voiceBackendDriver === 'laravel' ? 'laravel' : 'php';
    const WORKLET_URL = cfg.voiceWorkletUrl || 'assets/js/components/voice-audio-worklet.js';
    const PLAYBACK_WORKLET_URL = cfg.voicePlaybackWorkletUrl || 'assets/js/components/voice-playback-worklet.js';

    const TOOL_STATUS_LABELS = {
        check_availability: 'Checking live room availability...',
        estimate_price: 'Calculating verified stay pricing...',
        get_cancellation_policy: 'Checking cancellation deadlines...',
        validate_promo: 'Checking resort promotions...',
        get_room_details: 'Checking accommodation details...',
        recommend_accommodation: 'Finding the best room match...',
        lookup_verified_booking: 'Checking verified booking status...',
    };

    function resolveVoiceApiUrl(laravelPath) {
        if (VOICE_DRIVER === 'laravel') {
            return (cfg.laravelVoiceBaseUrl || '/api/v1/voice') + laravelPath;
        }
        if (cfg.voiceApiUrl) {
            return cfg.voiceApiUrl;
        }
        const path = window.location.pathname || '';
        return path.indexOf('/frontend/') !== -1
            ? '../backend/api/voice_assistant_api.php'
            : 'backend/api/voice_assistant_api.php';
    }

    function arrayBufferToBase64(buffer) {
        const bytes = new Uint8Array(buffer);
        const chunkSize = 0x8000;
        let binary = '';
        for (let i = 0; i < bytes.length; i += chunkSize) {
            binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunkSize));
        }
        return btoa(binary);
    }

    function base64ToInt16Array(base64) {
        const binary = atob(base64);
        const len = binary.length;
        const bytes = new Uint8Array(len);
        for (let i = 0; i < len; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return new Int16Array(bytes.buffer, bytes.byteOffset, Math.floor(bytes.byteLength / 2));
    }

    function sanitizeBookingUrl(url) {
        const clean = String(url || '').trim();
        const allowed = /^(book|rooms|my_booking|contact|location|gallery|discount_booking\.php|cancel_booking|checkin)(\?[a-zA-Z0-9_=&%\-\.]*)?(#[\w\-]+)?$/;
        return allowed.test(clean) ? clean : null;
    }

    class SfbcVoiceAssistant {
        constructor() {
            this.panel = null;
            this.chatBox = null;
            this.orb = null;
            this.state = 'idle'; // idle | connecting | listening | processing | speaking | muted | error
            this.isOpen = false;
            this.isFullscreen = false;
            this.isConnected = false;
            this.isSetupComplete = false;
            this.isMicMuted = false;
            this.isSpeakerMuted = false;
            this.isPlaybackPaused = false;
            this.speakerVolume = 0.92;
            this.transcriptVisible = true;
            this.selectedLanguage = '';
            this.sessionToken = null; // Used by Laravel driver

            // WebSocket & session management
            this.ws = null;
            this.setupTimeoutTimer = null;
            this.resumptionHandle = null;
            this.intentionalClose = false;
            this.muteIdleTimer = null;
            this.pausedDueToMuteTimeout = false;
            this.pendingToolIds = new Set();
            this.cancelledToolIds = new Set();
            this.reconnectingForLanguage = false;

            // Web Audio API (Capture)
            this.mediaStream = null;
            this.captureCtx = null;
            this.captureSource = null;
            this.captureAnalyser = null;
            this.captureWorklet = null;
            this.captureScriptNode = null;
            this.captureSilentGain = null;

            // Web Audio API (24kHz Gapless Ring-Buffered Playback)
            this.playbackCtx = null;
            this.playbackGain = null;
            this.playbackTone = null;
            this.playbackAnalyser = null;
            this.playbackWorklet = null;
            this.isWorkletPlaying = false;
            this.activeAudioSources = new Set();
            this.nextPlayTime = 0;
            this.playbackEndTimer = null;
            this.meterRafId = null;
            this.bargeInFrames = 0;

            // Live Transcription buffers
            this.currentUserTranscript = '';
            this.currentModelTranscript = '';
            this.activeUserBubble = null;
            this.activeModelBubble = null;

            // Adaptive Client-Side Hybrid VAD (fast end-of-speech + background noise resilience)
            this.vadNoiseFloor = 0.025;
            this.vadUserSpeaking = false;
            this.vadSpeechFrames = 0;
            this.vadSpeechMs = 0;
            this.vadSilenceMs = 0;
            this.vadPeakLevel = 0;
            this.vadMinDuringSpeech = 1;
            this.vadAwaitingResponse = false;
            this.vadResponseTimeout = null;

            this._init();
        }

        _init() {
            this.panel = document.getElementById('sfbcVoicePanel');
            this.chatBox = document.getElementById('sfbcChatBox');
            if (!this.panel) return;

            this.els = {
                orbCanvas: document.getElementById('sfbcVoiceOrbCanvas'),
                orbStageBtn: document.getElementById('sfbcVoiceOrbBtn'),
                waveBars: document.getElementById('sfbcVoiceWaveBars'),
                statusText: document.getElementById('sfbcVoiceStatusText'),
                statusSubtext: document.getElementById('sfbcVoiceStatusSubtext'),
                liveCaption: document.getElementById('sfbcVoiceLiveCaption'),
                transcriptBox: document.getElementById('sfbcVoiceTranscript'),
                transcriptWrap: document.getElementById('sfbcVoiceTranscriptWrap'),
                cardsBar: document.getElementById('sfbcVoiceActionCards'),
                errorBanner: document.getElementById('sfbcVoiceErrorBanner'),
                errorMsg: document.getElementById('sfbcVoiceErrorMsg'),
                langSelect: document.getElementById('sfbcVoiceLangSelect'),
                startBtn: document.getElementById('sfbcVoiceStartBtn'),
                muteBtn: document.getElementById('sfbcVoiceMuteBtn'),
                endBtn: document.getElementById('sfbcVoiceEndBtn'),
                switchTextBtn: document.getElementById('sfbcVoiceSwitchTextBtn'),
                toggleTranscriptBtn: document.getElementById('sfbcVoiceTranscriptToggleBtn'),
                fullscreenBtn: document.getElementById('sfbcVoiceFullscreenBtn'),
                fsExpandIcon: document.getElementById('sfbcVoiceFsExpandIcon'),
                fsShrinkIcon: document.getElementById('sfbcVoiceFsShrinkIcon'),
                speakerBtn: document.getElementById('sfbcVoiceSpeakerBtn'),
                volumeSlider: document.getElementById('sfbcVoiceVolumeSlider'),
                pauseAudioBtn: document.getElementById('sfbcVoicePauseAudioBtn'),
                moreBtn: document.getElementById('sfbcVoiceMoreBtn'),
                moreMenu: document.getElementById('sfbcVoiceMoreMenu'),
                textInput: document.getElementById('sfbcVoiceTextInput'),
                textSendBtn: document.getElementById('sfbcVoiceTextSendBtn'),
            };

            if (window.SfbcVoiceOrb && this.els.orbCanvas) {
                this.orb = new window.SfbcVoiceOrb(this.els.orbCanvas, this.els.waveBars);
            }

            // The legacy key also contained guesses from text chat. Only restore explicit choices.
            try {
                const savedLang = sessionStorage.getItem('sfbc_voice_language_choice');
                if (savedLang !== null && this.els.langSelect) {
                    this.els.langSelect.value = savedLang;
                    this.selectedLanguage = this.els.langSelect.value;
                    if (typeof window.sfbcSyncLanguageFromVoice === 'function') {
                        window.sfbcSyncLanguageFromVoice(this.selectedLanguage);
                    }
                }
            } catch (e) {}

            this._bindEvents();
            this._updateControlStates();
        }

        _bindEvents() {
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && this.isOpen) {
                    if (this.els.moreMenu && !this.els.moreMenu.hidden) {
                        this._toggleMoreMenu(false);
                        return;
                    }
                    if (this.isFullscreen) {
                        this.toggleFullscreen(false);
                    } else {
                        this.closePanel(true);
                    }
                }
            });

            document.addEventListener('click', (event) => {
                if (!this.els.moreMenu || this.els.moreMenu.hidden) return;
                const target = event.target;
                if (this.els.moreMenu.contains(target) || (this.els.moreBtn && this.els.moreBtn.contains(target))) {
                    return;
                }
                this._toggleMoreMenu(false);
            });

            window.addEventListener('resize', () => {
                if (this.isOpen && this.orb) {
                    this.orb.resize();
                }
            });

            window.addEventListener('pagehide', () => {
                this._cleanupSession(true, true);
            });

            if (this.els.fullscreenBtn) {
                this.els.fullscreenBtn.addEventListener('click', () => {
                    this.toggleFullscreen();
                });
            }

            if (this.els.startBtn) {
                this.els.startBtn.addEventListener('click', () => {
                    this.startConversation();
                });
            }

            if (this.els.orbStageBtn) {
                this.els.orbStageBtn.addEventListener('click', () => {
                    if (!this.isConnected && this.state !== 'connecting') {
                        this.startConversation();
                    } else if (this.state === 'speaking') {
                        // Tap orb while AI is speaking to interrupt cleanly
                        this.interruptPlayback(true);
                    } else if (this.isMicMuted) {
                        this.toggleMicMute(false);
                    } else if (this.state === 'listening') {
                        // Manual tap-to-send fallback for noisy rooms: immediately finalize speech turn
                        this._flushSpeechTurnToModel(true);
                    }
                });
            }

            if (this.els.muteBtn) {
                this.els.muteBtn.addEventListener('click', () => {
                    this.toggleMicMute();
                });
            }

            if (this.els.endBtn) {
                this.els.endBtn.addEventListener('click', () => {
                    if (this.isConnected || this.state === 'connecting') {
                        this.endConversation();
                    } else {
                        this.switchToTextMode();
                    }
                });
            }

            if (this.els.moreBtn) {
                this.els.moreBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    this._toggleMoreMenu();
                });
            }

            if (this.els.textInput) {
                const syncSendVisibility = () => {
                    if (!this.els.textSendBtn) return;
                    const hasText = Boolean(this.els.textInput.value.trim());
                    this.els.textSendBtn.hidden = !hasText;
                };
                this.els.textInput.addEventListener('input', syncSendVisibility);
                this.els.textInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter' && !e.shiftKey) {
                        e.preventDefault();
                        this.sendTypedVoiceMessage();
                    }
                });
            }

            if (this.els.textSendBtn) {
                this.els.textSendBtn.addEventListener('click', () => {
                    this.sendTypedVoiceMessage();
                });
            }

            if (this.els.switchTextBtn) {
                this.els.switchTextBtn.addEventListener('click', () => {
                    this.switchToTextMode();
                });
            }

            if (this.els.toggleTranscriptBtn) {
                this.els.toggleTranscriptBtn.addEventListener('click', () => {
                    this.transcriptVisible = !this.transcriptVisible;
                    if (this.els.transcriptWrap) {
                        this.els.transcriptWrap.classList.toggle('is-collapsed', !this.transcriptVisible);
                    }
                    this.els.toggleTranscriptBtn.setAttribute('aria-pressed', String(this.transcriptVisible));
                    this.els.toggleTranscriptBtn.title = this.transcriptVisible ? 'Hide live transcript' : 'Show live transcript';
                });
            }

            if (this.els.langSelect) {
                this.els.langSelect.addEventListener('change', () => {
                    const nextLang = this.els.langSelect.value || '';
                    this.setLanguage(nextLang, true);
                });
            }

            if (this.els.speakerBtn) {
                this.els.speakerBtn.addEventListener('click', () => {
                    this.isSpeakerMuted = !this.isSpeakerMuted;
                    this._applySpeakerGain();
                    this._updateControlStates();
                });
            }

            if (this.els.volumeSlider) {
                this.els.volumeSlider.addEventListener('input', () => {
                    const val = Number(this.els.volumeSlider.value);
                    this.speakerVolume = Math.max(0, Math.min(1, isNaN(val) ? 0.92 : val / 100));
                    if (this.speakerVolume > 0 && this.isSpeakerMuted) {
                        this.isSpeakerMuted = false;
                    }
                    this._applySpeakerGain();
                    this._updateControlStates();
                });
            }

            if (this.els.pauseAudioBtn) {
                this.els.pauseAudioBtn.addEventListener('click', () => {
                    this.togglePlaybackPause();
                });
            }
        }

        openPanel(autoStart = true) {
            if (!this.panel) return;
            if (typeof window.sfbcStopDictation === 'function') {
                window.sfbcStopDictation();
            }

            // Ensure the parent chat widget box is open so Voice Mode appears right inside the chat
            if (typeof window.sfbcToggleChat === 'function') {
                window.sfbcToggleChat(true);
            }

            // Sync language from Text Mode selector if user changed it there
            const textLangEl = document.getElementById('sfbcLangSelect');
            if (textLangEl && textLangEl.value !== this.selectedLanguage) {
                this.selectedLanguage = textLangEl.value || '';
                if (this.els.langSelect) {
                    this.els.langSelect.value = this.selectedLanguage;
                }
            }

            this._hideError();
            this.panel.hidden = false;
            this.isOpen = true;
            if (this.chatBox) {
                this.chatBox.classList.add('sfbc-voice-active');
            }

            if (this.orb) {
                this.orb.setState('idle');
                this.orb.start();
                requestAnimationFrame(() => {
                    if (this.orb) this.orb.resize();
                });
            }

            this._setState('idle', 'Ready to talk', 'Tap the microphone or orb to start a live voice conversation');

            if (autoStart && !this.isConnected && this.state !== 'connecting') {
                this.startConversation();
            }
        }

        toggleFullscreen(forceState) {
            if (!this.panel) return;
            const next = typeof forceState === 'boolean' ? forceState : !this.isFullscreen;
            this.isFullscreen = next;
            this.panel.classList.toggle('is-fullscreen', next);
            if (this.els.fullscreenBtn) {
                this.els.fullscreenBtn.setAttribute('aria-pressed', String(next));
                this.els.fullscreenBtn.title = next ? 'Dock inside chat box' : 'Expand to full screen';
            }
            if (this.els.fsExpandIcon) this.els.fsExpandIcon.style.display = next ? 'none' : 'block';
            if (this.els.fsShrinkIcon) this.els.fsShrinkIcon.style.display = next ? 'block' : 'none';
            requestAnimationFrame(() => {
                if (this.orb) this.orb.resize();
            });
        }

        closePanel(keepChatOpen = true) {
            this._toggleMoreMenu(false);
            this._cleanupSession(true);
            if (this.orb) this.orb.stop();
            this.isOpen = false;
            if (this.isFullscreen) {
                this.toggleFullscreen(false);
            }
            if (this.panel) {
                this.panel.hidden = true;
            }
            if (this.chatBox) {
                this.chatBox.classList.remove('sfbc-voice-active');
            }
            if (keepChatOpen) {
                const shouldFocusInput = typeof window.sfbcShouldAutoFocusInput === 'function'
                    ? window.sfbcShouldAutoFocusInput()
                    : !(window.matchMedia && (
                        window.matchMedia('(pointer: coarse)').matches ||
                        window.matchMedia('(hover: none)').matches ||
                        window.matchMedia('(max-width: 768px)').matches
                    ));
                if (shouldFocusInput) {
                    const inputEl = document.getElementById('sfbcChatInput');
                    if (inputEl) {
                        setTimeout(() => inputEl.focus(), 50);
                    }
                } else if (this.chatBox) {
                    setTimeout(() => {
                        try {
                            this.chatBox.focus({ preventScroll: true });
                        } catch (e) {
                            this.chatBox.focus();
                        }
                    }, 50);
                }
            }
        }

        // Backward-compatible aliases
        openModal(autoStart = true) {
            this.openPanel(autoStart);
        }

        closeModal(openTextChat = true) {
            this.closePanel(openTextChat);
        }

        switchToTextMode() {
            this.closePanel(true);
        }

        setLanguage(lang, fromVoiceUi = false) {
            const clean = String(lang || '');
            this.selectedLanguage = clean;
            try { sessionStorage.setItem('sfbc_voice_language_choice', clean); } catch (e) {}

            if (this.els.langSelect && this.els.langSelect.value !== clean) {
                this.els.langSelect.value = clean;
            }
            if (fromVoiceUi && typeof window.sfbcSyncLanguageFromVoice === 'function') {
                window.sfbcSyncLanguageFromVoice(clean);
            }

            // If actively connected, reconnect seamlessly with fresh server-locked language prompt
            // while carrying over conversation context (do not reuse old resumption handle since systemInstruction updates)
            if (this.isConnected && this.isOpen && !this.reconnectingForLanguage) {
                this.reconnectingForLanguage = true;
                this.resumptionHandle = null;
                this._appendSystemNotice(
                    clean
                        ? 'Switching voice language to ' + clean + '...'
                        : 'Switching to automatic language detection...'
                );
                this._cleanupWebSocketOnly();
                this.startConversation(false).finally(() => {
                    this.reconnectingForLanguage = false;
                });
            }
        }

        async startConversation(isResume = false) {
            if (this.state === 'connecting') return;
            this._hideError();

            // 1. Check secure context & WebRTC/mediaDevices support
            if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                this._setState('error', 'Microphone unavailable', 'Voice mode requires HTTPS or localhost in a modern browser.');
                this._showError(
                    'Microphone access requires a secure connection (HTTPS or localhost) and a modern browser. You can switch to Text Mode anytime.'
                );
                return;
            }

            this._setState('connecting', isResume ? 'Reconnecting...' : 'Connecting...', 'Preparing microphone...');

            // 2. Request microphone permission & initialize Web Audio capture/playback
            try {
                await this._ensureAudioPipelines();
            } catch (err) {
                this._handleMicError(err);
                return;
            }

            this._setState('connecting', isResume ? 'Reconnecting...' : 'Connecting...', 'Authorizing secure voice session...');

            // 3. Mint short-lived server-constrained ephemeral token from PHP or Laravel backend
            let sessionData;
            try {
                sessionData = await this._requestEphemeralSession(isResume ? this.resumptionHandle : null);
            } catch (err) {
                this._cleanupAudioOnly();
                this._setState('error', 'Connection failed', 'Could not reach the voice service.');
                this._showError(err && err.message ? err.message : 'Unable to start a voice session right now. Please try again or switch to Text Mode.');
                return;
            }

            if (!sessionData || !sessionData.success || !sessionData.token) {
                this._cleanupAudioOnly();
                this._setState('error', 'Voice service unavailable', 'Please try again or use Text Mode.');
                this._showError((sessionData && sessionData.error) || 'Voice Assistant could not initialize. You can continue in Text Mode.');
                return;
            }

            if (sessionData.session_token) {
                this.sessionToken = sessionData.session_token;
            }

            this._setState('connecting', isResume ? 'Reconnecting...' : 'Connecting...', 'Opening live Gemini audio stream...');

            // 4. Open constrained Gemini Live WebSocket directly with ephemeral token
            const wsUrl = `${sessionData.ws_url}?access_token=${encodeURIComponent(sessionData.token)}`;
            this.intentionalClose = false;
            this.isSetupComplete = false;
            this.pausedDueToMuteTimeout = false;
            this._clearSetupTimeout();

            // Guard against silent network stall during WebSocket setup handshake
            this.setupTimeoutTimer = setTimeout(() => {
                if (!this.isSetupComplete && this.state === 'connecting') {
                    this._cleanupSession(false);
                    this._setState('error', 'Connection timed out', 'Could not connect to Gemini Live audio stream');
                    this._showError('Voice connection timed out. Please check your internet connection and tap Start Voice, or switch to Text Mode.');
                }
            }, 14000);

            try {
                this.ws = new WebSocket(wsUrl);
                // Decode binary frames synchronously so a later frame cannot overtake audio.
                this.ws.binaryType = 'arraybuffer';
            } catch (err) {
                this._clearSetupTimeout();
                this._cleanupAudioOnly();
                this._setState('error', 'WebSocket blocked', 'Browser could not open live voice connection.');
                this._showError('Could not establish a real-time WebSocket connection. Please check your network or switch to Text Mode.');
                return;
            }

            this.ws.onopen = () => {
                this.isConnected = true;
                // Minimal setup handshake (server-locked bidiGenerateContentSetup is enforced by Gemini)
                this._sendWsJson({
                    setup: {
                        model: sessionData.model || 'models/gemini-4-live',
                    },
                });
            };

            this.ws.onmessage = (event) => {
                try {
                    let text;
                    if (typeof event.data === 'string') {
                        text = event.data;
                    } else if (event.data instanceof ArrayBuffer) {
                        text = new TextDecoder('utf-8').decode(event.data);
                    } else {
                        return;
                    }
                    const payload = JSON.parse(text);
                    this._handleServerMessage(payload, sessionData);
                } catch (parseErr) {
                    // Ignore malformed frame safely
                }
            };

            this.ws.onerror = () => {
                this._clearSetupTimeout();
                if (!this.intentionalClose) {
                    this._setState('error', 'Connection interrupted', 'Network error on live voice stream.');
                }
            };

            this.ws.onclose = (closeEvent) => {
                this._clearSetupTimeout();
                const code = closeEvent ? closeEvent.code : 1000;
                const wasIntentional = this.intentionalClose;
                const wasMutedPause = this.pausedDueToMuteTimeout;
                this.isConnected = false;
                this.isSetupComplete = false;
                this.ws = null;

                if (wasIntentional || wasMutedPause) {
                    return;
                }

                // Handle Gemini Live 120s inactivity timeout (1008) gracefully
                if (code === 1008) {
                    this._cleanupAudioOnly();
                    this._setState('idle', 'Session paused due to inactivity', 'Tap Start Voice to resume your conversation');
                    this._appendSystemNotice('Voice session paused after inactivity. Tap the orb or Start button to resume.');
                    return;
                }

                // Attempt one transparent reconnect if we have a resumption handle and unexpected drop occurred
                if (this.resumptionHandle && this.isOpen && code !== 1000) {
                    this._appendSystemNotice('Reconnecting live voice session...');
                    this.startConversation(true);
                    return;
                }

                this._cleanupAudioOnly();
                this._setState('idle', 'Disconnected', 'Tap the microphone or orb to reconnect');
                if (code !== 1000) {
                    this._showError('Voice connection closed unexpectedly (code ' + code + '). Tap Start Voice to reconnect or switch to Text Mode.');
                }
            };
        }

        _clearSetupTimeout() {
            if (this.setupTimeoutTimer) {
                clearTimeout(this.setupTimeoutTimer);
                this.setupTimeoutTimer = null;
            }
        }

        _handleServerMessage(msg, sessionData) {
            // 1. Setup Complete -> start streaming mic (prior history is already grounded in server systemInstruction)
            if (msg.setupComplete !== undefined) {
                this._clearSetupTimeout();
                this.isSetupComplete = true;
                this._resetVadState();

                this.isMicMuted = false;
                this._setWorkletMuted(false);
                this._startAudioMeterLoop();
                this._setState(
                    'listening',
                    'Listening...',
                    this.selectedLanguage
                        ? 'Speaking in ' + this.selectedLanguage + ' · Talk naturally anytime'
                        : 'Talk naturally in English, Tagalog, or Bisaya'
                );
                return;
            }

            // 2. Session Resumption handle updates
            if (msg.sessionResumptionUpdate && msg.sessionResumptionUpdate.newHandle) {
                this.resumptionHandle = String(msg.sessionResumptionUpdate.newHandle);
            }

            // 3. GoAway warning before ~10-min connection rollover -> reconnect smoothly
            if (msg.goAway) {
                this._appendSystemNotice('Refreshing voice connection seamlessly...');
                if (this.resumptionHandle) {
                    this._cleanupWebSocketOnly();
                    this.startConversation(true);
                }
                return;
            }

            // 4. Tool Call Cancellation (guest interrupted before tool finished)
            if (msg.toolCallCancellation && Array.isArray(msg.toolCallCancellation.ids)) {
                msg.toolCallCancellation.ids.forEach((id) => {
                    this.cancelledToolIds.add(String(id));
                    this.pendingToolIds.delete(String(id));
                });
            }

            // 5. Real-Time Backend Tool Calls (live MySQL availability, pricing, policies, OTP booking)
            if (msg.toolCall && Array.isArray(msg.toolCall.functionCalls)) {
                this._clearVadResponseTimeout();
                this.vadAwaitingResponse = false;
                this._handleToolCalls(msg.toolCall.functionCalls);
            }

            // 6. Server Content (audio parts, transcriptions, interruption, turn completion)
            if (msg.serverContent) {
                const sc = msg.serverContent;

                // Barge-In Interruption: immediately clear audio queue & stop active playback
                if (sc.interrupted === true) {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this.interruptPlayback(false);
                    this._finalizeModelTranscript(true);
                    if (!this.isMicMuted) {
                        this._setState('listening', 'Listening...', 'Interrupted — go ahead, I am listening');
                    }
                }

                // Interim user speech caption
                if (sc.interimInputTranscription && sc.interimInputTranscription.text) {
                    const interimText = String(sc.interimInputTranscription.text).trim();
                    this._updateLiveCaption('You: ' + sc.interimInputTranscription.text);
                    if (interimText && this.state === 'listening' && !this.vadAwaitingResponse) {
                        this.vadUserSpeaking = true;
                        this.vadSpeechMs = Math.max(this.vadSpeechMs, 300);
                        this.vadSilenceMs = 0;
                        if (this.els.statusText) {
                            this.els.statusText.textContent = 'Hearing you...';
                        }
                    }
                }

                // Finalized / incremental user speech transcript
                if (sc.inputTranscription && sc.inputTranscription.text) {
                    const userChunk = String(sc.inputTranscription.text).trim();
                    this._appendUserTranscriptChunk(sc.inputTranscription.text);
                    if (userChunk && this.state === 'listening' && !this.vadAwaitingResponse) {
                        this.vadUserSpeaking = true;
                        this.vadSpeechMs = Math.max(this.vadSpeechMs, 300);
                        this.vadSilenceMs = 0;
                        if (this.els.statusText) {
                            this.els.statusText.textContent = 'Hearing you...';
                        }
                    }
                }

                // Incremental AI spoken transcript
                if (sc.outputTranscription && sc.outputTranscription.text) {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this._finalizeUserTranscript();
                    this._appendModelTranscriptChunk(sc.outputTranscription.text);
                }

                // Process ALL parts in modelTurn (audio chunks & any text parts)
                if (sc.modelTurn && Array.isArray(sc.modelTurn.parts)) {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this._finalizeUserTranscript();
                    for (const part of sc.modelTurn.parts) {
                        if (part.inlineData && part.inlineData.data) {
                            const mime = String(part.inlineData.mimeType || '');
                            if (mime === '' || mime.indexOf('audio/pcm') === 0) {
                                this._enqueuePcm24kAudio(part.inlineData.data);
                            }
                        }
                    }
                }

                // Turn complete / idle handling
                if (sc.turnComplete === true || sc.interactionStatus === 'IDLE') {
                    this._clearVadResponseTimeout();
                    this.vadAwaitingResponse = false;
                    this._finalizeUserTranscript();
                    this._finalizeModelTranscript(false);
                    if (this.playbackWorklet && this.playbackWorklet.port) {
                        try {
                            this.playbackWorklet.port.postMessage({ type: 'flush' });
                        } catch (e) {}
                    } else {
                        this._scheduleReturnToListeningAfterPlayback();
                    }
                }
            }
        }

        async _handleToolCalls(functionCalls) {
            if (!functionCalls.length) return;

            const firstTool = functionCalls[0] && functionCalls[0].name ? functionCalls[0].name : '';
            const statusLabel = TOOL_STATUS_LABELS[firstTool] || 'Checking live resort information...';
            this._setState('processing', statusLabel, 'Fetching verified data from Santa Fe Beach Club');

            const responses = [];

            for (const call of functionCalls) {
                const callId = String(call.id || '');
                const toolName = String(call.name || '');
                const args = (call.args && typeof call.args === 'object') ? call.args : {};

                if (callId) this.pendingToolIds.add(callId);

                try {
                    const data = await this._callBackendTool(toolName, args);
                    if (callId && this.cancelledToolIds.has(callId)) {
                        this.cancelledToolIds.delete(callId);
                        continue;
                    }

                    if (Array.isArray(data.room_cards) && data.room_cards.length > 0) {
                        this._renderActionCards(data.room_cards);
                    }

                    responses.push({
                        id: callId,
                        name: toolName,
                        response: {
                            result: data.result || data,
                        },
                    });
                } catch (err) {
                    if (callId && this.cancelledToolIds.has(callId)) {
                        this.cancelledToolIds.delete(callId);
                        continue;
                    }
                    responses.push({
                        id: callId,
                        name: toolName,
                        response: {
                            error: 'Unable to query resort database right now. Please advise the guest to try again or check our booking page.',
                        },
                    });
                } finally {
                    if (callId) this.pendingToolIds.delete(callId);
                }
            }

            if (responses.length > 0 && this.ws && this.ws.readyState === WebSocket.OPEN) {
                this._sendWsJson({
                    toolResponse: {
                        functionResponses: responses,
                    },
                });
            }
        }

        async _ensureAudioPipelines() {
            // Capture pipeline
            if (!this.mediaStream) {
                this.mediaStream = await navigator.mediaDevices.getUserMedia({
                    audio: {
                        echoCancellation: true,
                        noiseSuppression: true,
                        autoGainControl: true,
                        channelCount: 1,
                    },
                    video: false,
                });
            }

            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!this.captureCtx || this.captureCtx.state === 'closed') {
                this.captureCtx = new AudioCtx();
            }
            if (this.captureCtx.state === 'suspended') {
                await this.captureCtx.resume();
            }

            this.captureSource = this.captureCtx.createMediaStreamSource(this.mediaStream);
            this.captureAnalyser = this.captureCtx.createAnalyser();
            this.captureAnalyser.fftSize = 256;
            this.captureAnalyser.smoothingTimeConstant = 0.72;
            this.captureSource.connect(this.captureAnalyser);

            // Prevent feedback loop by routing processor output through a zero-gain node
            this.captureSilentGain = this.captureCtx.createGain();
            this.captureSilentGain.gain.value = 0;
            this.captureSilentGain.connect(this.captureCtx.destination);

            let workletLoaded = false;
            if (this.captureCtx.audioWorklet && typeof this.captureCtx.audioWorklet.addModule === 'function') {
                try {
                    await this.captureCtx.audioWorklet.addModule(WORKLET_URL);
                    this.captureWorklet = new AudioWorkletNode(this.captureCtx, 'sfbc-pcm-capture-processor', {
                        processorOptions: {
                            targetSampleRate: 16000,
                            chunkSamples: 1600,
                        },
                    });
                    this.captureWorklet.port.onmessage = (e) => {
                        const data = e.data || {};
                        if (data.type === 'pcm' && data.pcmBuffer) {
                            this._sendMicPcmChunk(data.pcmBuffer, Number(data.rms) || 0);
                        }
                    };
                    this.captureAnalyser.connect(this.captureWorklet);
                    this.captureWorklet.connect(this.captureSilentGain);
                    workletLoaded = true;
                } catch (workletErr) {
                    workletLoaded = false;
                }
            }

            // Fallback to ScriptProcessorNode if AudioWorklet is unavailable
            if (!workletLoaded) {
                const ratio = this.captureCtx.sampleRate / 16000;
                this.captureScriptNode = this.captureCtx.createScriptProcessor(4096, 1, 1);
                this.captureScriptNode.onaudioprocess = (ev) => {
                    if (this.isMicMuted || !this.isSetupComplete) return;
                    const input = ev.inputBuffer.getChannelData(0);
                    const outLen = Math.floor(input.length / ratio);
                    const pcm = new Int16Array(outLen);
                    let sumSq = 0;
                    for (let i = 0; i < outLen; i++) {
                        const s = input[Math.min(input.length - 1, Math.floor(i * ratio))] || 0;
                        sumSq += s * s;
                        const c = s < -1 ? -1 : (s > 1 ? 1 : s);
                        pcm[i] = c < 0 ? c * 0x8000 : c * 0x7FFF;
                    }
                    const rms = outLen > 0 ? Math.min(1, Math.sqrt(sumSq / outLen) * 3.2) : 0;
                    this._sendMicPcmChunk(pcm.buffer, rms);
                };
                this.captureAnalyser.connect(this.captureScriptNode);
                this.captureScriptNode.connect(this.captureSilentGain);
            }

            // Keep PCM at its source rate and let the browser resample the
            // continuous output, avoiding linear interpolation on speech.
            if (!this.playbackCtx || this.playbackCtx.state === 'closed') {
                try {
                    this.playbackCtx = new AudioCtx({ sampleRate: 24000, latencyHint: 'playback' });
                } catch (error) {
                    this.playbackCtx = new AudioCtx();
                }
            }
            if (this.playbackCtx.state === 'suspended' && !this.isPlaybackPaused) {
                await this.playbackCtx.resume();
            }

            if (!this.playbackGain) {
                this.playbackGain = this.playbackCtx.createGain();
                this.playbackAnalyser = this.playbackCtx.createAnalyser();
                this.playbackAnalyser.fftSize = 256;
                this.playbackAnalyser.smoothingTimeConstant = 0.68;

                // Gently soften the upper midrange on both playback paths.
                // Keep the microphone and the high-frequency consonants intact.
                this.playbackTone = this.playbackCtx.createBiquadFilter();
                this.playbackTone.type = 'peaking';
                this.playbackTone.frequency.value = 2100;
                this.playbackTone.Q.value = 1.4;
                this.playbackTone.gain.value = -2;
                this.playbackGain.connect(this.playbackTone);
                this.playbackTone.connect(this.playbackAnalyser);
                this.playbackAnalyser.connect(this.playbackCtx.destination);
                this._applySpeakerGain();
            }

            if (!this.playbackWorklet && this.playbackCtx.audioWorklet && typeof this.playbackCtx.audioWorklet.addModule === 'function') {
                try {
                    await this.playbackCtx.audioWorklet.addModule(PLAYBACK_WORKLET_URL);
                    this.playbackWorklet = new AudioWorkletNode(this.playbackCtx, 'sfbc-pcm-playback-processor', {
                        outputChannelCount: [1],
                        processorOptions: {
                            inputSampleRate: 24000,
                        },
                    });
                    this.playbackWorklet.port.onmessage = (e) => {
                        const msg = e.data || {};
                        if (msg.type === 'playing') {
                            this.isWorkletPlaying = true;
                        } else if (msg.type === 'drained') {
                            this.isWorkletPlaying = false;
                            this._onPlaybackDrained();
                        }
                    };
                    this.playbackWorklet.connect(this.playbackGain);
                } catch (pbErr) {
                    this.playbackWorklet = null;
                }
            }
        }

        _resetVadState() {
            this._clearVadResponseTimeout();
            this.vadNoiseFloor = 0.025;
            this.vadUserSpeaking = false;
            this.vadSpeechFrames = 0;
            this.vadSpeechMs = 0;
            this.vadSilenceMs = 0;
            this.vadPeakLevel = 0;
            this.vadMinDuringSpeech = 1;
            this.vadAwaitingResponse = false;
        }

        _resetVadUtterance() {
            this.vadUserSpeaking = false;
            this.vadSpeechFrames = 0;
            this.vadSpeechMs = 0;
            this.vadSilenceMs = 0;
            this.vadPeakLevel = 0;
            this.vadMinDuringSpeech = 1;
        }

        _clearVadResponseTimeout() {
            if (this.vadResponseTimeout) {
                clearTimeout(this.vadResponseTimeout);
                this.vadResponseTimeout = null;
            }
        }

        _flushSpeechTurnToModel(isManualTap = false) {
            if (!this.isConnected || !this.isSetupComplete) return;
            if (!this.ws || this.ws.readyState !== WebSocket.OPEN) return;

            // Hybrid VAD end-of-speech prompt: bypasses slow server silence wait
            this._sendWsJson({ realtimeInput: { audioStreamEnd: true } });
            this._resetVadUtterance();
            this.vadAwaitingResponse = true;

            this._setState(
                'processing',
                'Thinking...',
                isManualTap ? 'Processing what you said...' : 'Preparing your answer...'
            );

            // Safety guard: if Gemini proactively ignores background noise and emits no turn within 7s, return smoothly to Listening
            this._clearVadResponseTimeout();
            this.vadResponseTimeout = setTimeout(() => {
                this.vadResponseTimeout = null;
                if (this.vadAwaitingResponse && this.isConnected && this.pendingToolIds.size === 0 && !this.isWorkletPlaying && this.activeAudioSources.size === 0) {
                    this.vadAwaitingResponse = false;
                    if (!this.isMicMuted) {
                        this._setState('listening', 'Listening...', 'Ready — speak clearly or closer to your mic');
                    }
                }
            }, 7000);
        }

        _sendMicPcmChunk(arrayBuffer, rms = 0) {
            if (!this.isConnected || !this.isSetupComplete || this.isMicMuted) return;
            if (!this.ws || this.ws.readyState !== WebSocket.OPEN) return;

            const level = Number(rms) || 0;
            const speechStartThresh = Math.max(0.042, this.vadNoiseFloor * 2.2 + 0.018);
            const speechHoldThresh = Math.max(0.028, this.vadNoiseFloor * 1.48 + 0.012);

            // While waiting for Gemini to begin answering right after audioStreamEnd,
            // suppress quiet ambient room noise so it doesn't accidentally reopen the stream or delay the reply.
            if (this.vadAwaitingResponse) {
                if (level > speechStartThresh * 1.35) {
                    this.vadSpeechFrames += 1;
                    if (this.vadSpeechFrames >= 2) {
                        // Guest started speaking again before AI replied -> reopen audio stream
                        this._clearVadResponseTimeout();
                        this.vadAwaitingResponse = false;
                        this.vadUserSpeaking = true;
                        this.vadSpeechMs = 200;
                        this.vadSilenceMs = 0;
                        this.vadPeakLevel = level;
                        this.vadMinDuringSpeech = level;
                        this._setState('listening', 'Hearing you...', 'Pause when done, or tap the orb to send');
                    } else {
                        return;
                    }
                } else {
                    this.vadSpeechFrames = 0;
                    return;
                }
            }

            // Smart Echo Gate while AI is speaking:
            // On laptops/phones without headphones, faint speaker echo leaking past AEC can make Gemini
            // self-interrupt and sound broken/choppy. Only forward mic audio while AI speaks when the
            // guest clearly speaks up loudly over the AI (200ms sustained), or taps the orb to interrupt.
            if (this.state === 'speaking' || this.isWorkletPlaying) {
                const bargeInThresh = Math.max(0.15, this.vadNoiseFloor * 3.0 + 0.065);
                if (level > bargeInThresh) {
                    this.bargeInFrames += 1;
                    if (this.bargeInFrames < 2) {
                        return;
                    }
                } else {
                    this.bargeInFrames = 0;
                    return;
                }
            } else {
                this.bargeInFrames = 0;
            }

            // Stream 16kHz PCM audio chunk to Gemini Live
            const base64 = arrayBufferToBase64(arrayBuffer);
            this._sendWsJson({
                realtimeInput: {
                    audio: {
                        mimeType: 'audio/pcm;rate=16000',
                        data: base64,
                    },
                },
            });

            // Adaptive client-side Hybrid VAD (only while actively listening, not while AI is speaking)
            if (this.state === 'listening') {
                if (!this.vadUserSpeaking) {
                    if (level > speechStartThresh) {
                        this.vadSpeechFrames += 1;
                        if (this.vadSpeechFrames >= 2) {
                            this.vadUserSpeaking = true;
                            this.vadSpeechMs = 200;
                            this.vadSilenceMs = 0;
                            this.vadPeakLevel = level;
                            this.vadMinDuringSpeech = level;
                            if (this.els.statusText) {
                                this.els.statusText.textContent = 'Hearing you...';
                            }
                            if (this.els.statusSubtext) {
                                this.els.statusSubtext.textContent = 'Pause when done, or tap the orb to send';
                            }
                        }
                    } else {
                        this.vadSpeechFrames = 0;
                        // Adapt faster downward on quiet rooms, gently upward on ambient hum
                        const alpha = level < this.vadNoiseFloor ? 0.22 : 0.08;
                        this.vadNoiseFloor = Math.max(0.006, Math.min(0.22, this.vadNoiseFloor * (1 - alpha) + level * alpha));
                    }
                } else {
                    this.vadPeakLevel = Math.max(this.vadPeakLevel, level);
                    this.vadMinDuringSpeech = Math.min(this.vadMinDuringSpeech, level);
                    const dynamicHoldThresh = Math.max(speechHoldThresh, this.vadPeakLevel * 0.36);

                    if (level > dynamicHoldThresh) {
                        this.vadSpeechMs += 100;
                        this.vadSilenceMs = 0;
                        // Reject steady constant-volume background drones (electric fans / AC hum) so they never lock VAD
                        if (this.vadSpeechMs >= 1600 && this.vadPeakLevel < Math.max(0.14, this.vadMinDuringSpeech * 1.32)) {
                            this.vadNoiseFloor = Math.max(this.vadNoiseFloor, Math.min(0.22, level));
                            this._resetVadUtterance();
                            if (this.els.statusText) {
                                this.els.statusText.textContent = 'Listening...';
                            }
                            if (this.els.statusSubtext) {
                                this.els.statusSubtext.textContent = 'Talk naturally in English, Tagalog, or Bisaya';
                            }
                        }
                    } else {
                        this.vadSilenceMs += 100;
                        // Trigger Hybrid VAD finalization after ~800ms of silence following real speech
                        if (this.vadSpeechMs >= 300 && this.vadSilenceMs >= 800) {
                            this._flushSpeechTurnToModel(false);
                        } else if (this.vadSpeechMs < 300 && this.vadSilenceMs >= 400) {
                            // Brief transient click/bump — reset cleanly
                            this._resetVadUtterance();
                        }
                    }
                }
            }
        }

        _enqueuePcm24kAudio(base64Pcm) {
            if (!this.playbackCtx || !this.playbackGain) return;
            if (this.playbackCtx.state === 'suspended' && !this.isPlaybackPaused) {
                this.playbackCtx.resume().catch(() => {});
            }

            const int16 = base64ToInt16Array(base64Pcm);
            if (int16.length === 0) return;

            if (this.playbackEndTimer) {
                clearTimeout(this.playbackEndTimer);
                this.playbackEndTimer = null;
            }

            if (this.state !== 'speaking') {
                this._setState('speaking', 'Speaking...', 'Speak loudly or tap the orb to interrupt');
            }

            // Primary path: continuous real-time ring-buffered AudioWorklet (zero jitter gaps/clicks)
            if (this.playbackWorklet && this.playbackWorklet.port) {
                const copy = new Int16Array(int16.length);
                copy.set(int16);
                this.isWorkletPlaying = true;
                this.playbackWorklet.port.postMessage({ type: 'pcm', buffer: copy.buffer }, [copy.buffer]);
                return;
            }

            // Fallback path: keep adjacent buffers contiguous while audio is queued.
            const float32 = new Float32Array(int16.length);
            for (let i = 0; i < int16.length; i++) {
                float32[i] = int16[i] / 32768;
            }

            const audioBuffer = this.playbackCtx.createBuffer(1, float32.length, 24000);
            audioBuffer.copyToChannel(float32, 0);

            const src = this.playbackCtx.createBufferSource();
            src.buffer = audioBuffer;
            src.connect(this.playbackGain);

            const now = this.playbackCtx.currentTime;
            if (this.nextPlayTime <= now) {
                this.nextPlayTime = now + 0.24;
            }

            src.start(this.nextPlayTime);
            this.nextPlayTime += audioBuffer.duration;
            this.activeAudioSources.add(src);

            src.onended = () => {
                this.activeAudioSources.delete(src);
                if (this.activeAudioSources.size === 0 && this.state === 'speaking' && this.isConnected) {
                    this._scheduleReturnToListeningAfterPlayback();
                }
            };
        }

        _onPlaybackDrained() {
            if (!this.isConnected) return;
            if (this.pendingToolIds.size === 0 && !this.isWorkletPlaying && this.activeAudioSources.size === 0) {
                this._resetVadUtterance();
                this.bargeInFrames = 0;
                if (this.isMicMuted) {
                    this._setState('muted', 'Microphone muted', 'Tap Unmute to speak');
                } else if (this.state === 'speaking' || this.state === 'processing') {
                    this._setState('listening', 'Listening...', 'Go ahead, ask anything about your stay');
                }
            }
        }

        _scheduleReturnToListeningAfterPlayback() {
            if (this.playbackEndTimer) {
                clearTimeout(this.playbackEndTimer);
            }
            const remainingMs = this.playbackCtx
                ? Math.max(80, Math.round((this.nextPlayTime - this.playbackCtx.currentTime) * 1000) + 120)
                : 150;

            this.playbackEndTimer = setTimeout(() => {
                this.playbackEndTimer = null;
                if (!this.isConnected) return;
                if (this.activeAudioSources.size === 0 && this.pendingToolIds.size === 0) {
                    this._resetVadUtterance();
                    if (this.isMicMuted) {
                        this._setState('muted', 'Microphone muted', 'Tap Unmute to speak');
                    } else {
                        this._setState('listening', 'Listening...', 'Go ahead, ask anything about your stay');
                    }
                }
            }, remainingMs);
        }

        interruptPlayback(notifyUser = false) {
            this.isWorkletPlaying = false;
            this.bargeInFrames = 0;
            if (this.playbackWorklet && this.playbackWorklet.port) {
                try {
                    this.playbackWorklet.port.postMessage({ type: 'clear' });
                } catch (e) {}
            }
            for (const src of this.activeAudioSources) {
                try { src.stop(); } catch (e) {}
                try { src.disconnect(); } catch (e) {}
            }
            this.activeAudioSources.clear();
            this.nextPlayTime = 0;

            if (this.playbackEndTimer) {
                clearTimeout(this.playbackEndTimer);
                this.playbackEndTimer = null;
            }

            if (notifyUser && this.isConnected) {
                this._setState(
                    this.isMicMuted ? 'muted' : 'listening',
                    this.isMicMuted ? 'Microphone muted' : 'Listening...',
                    this.isMicMuted ? 'Tap Unmute to speak' : 'Go ahead, I am listening'
                );
            }
        }

        toggleMicMute(forceState) {
            const nextMuted = typeof forceState === 'boolean' ? forceState : !this.isMicMuted;
            this.isMicMuted = nextMuted;
            this._setWorkletMuted(nextMuted);

            if (nextMuted) {
                this._clearVadResponseTimeout();
                this.vadAwaitingResponse = false;
                this._resetVadUtterance();
                // Flush audio stream cleanly on mute
                if (this.ws && this.ws.readyState === WebSocket.OPEN && this.isSetupComplete) {
                    this._sendWsJson({ realtimeInput: { audioStreamEnd: true } });
                }
                if (this.state === 'listening') {
                    this._setState('muted', 'Microphone muted', 'Tap Unmute when ready to speak');
                }
                // Avoid hitting Gemini Live's 120s idle close while muted: cleanly pause upstream socket at 95s
                this._clearMuteIdleTimer();
                this.muteIdleTimer = setTimeout(() => {
                    if (this.isMicMuted && this.isConnected) {
                        this.pausedDueToMuteTimeout = true;
                        this._cleanupWebSocketOnly();
                        this._setState('muted', 'Paused while muted', 'Tap Unmute to reconnect seamlessly');
                    }
                }, 95000);
            } else {
                this._clearMuteIdleTimer();
                if (this.pausedDueToMuteTimeout || !this.isConnected) {
                    this.pausedDueToMuteTimeout = false;
                    this.startConversation(Boolean(this.resumptionHandle));
                    return;
                }
                if (this.state === 'muted') {
                    this._setState('listening', 'Listening...', 'Speak naturally anytime');
                }
            }

            this._updateControlStates();
        }

        async togglePlaybackPause() {
            if (!this.playbackCtx) return;
            if (this.isPlaybackPaused) {
                this.isPlaybackPaused = false;
                try { await this.playbackCtx.resume(); } catch (e) {}
            } else {
                this.isPlaybackPaused = true;
                try { await this.playbackCtx.suspend(); } catch (e) {}
            }
            this._updateControlStates();
        }

        endConversation() {
            this._toggleMoreMenu(false);
            this._finalizeUserTranscript();
            this._finalizeModelTranscript(false);
            this._updateLiveCaption('');
            this._cleanupSession(true);
            this._setState('idle', 'Voice ended', 'Tap the mic to talk again, or tap × for Text Mode');
        }

        _toggleMoreMenu(forceState) {
            if (!this.els.moreMenu || !this.els.moreBtn) return;
            const shouldOpen = typeof forceState === 'boolean' ? forceState : this.els.moreMenu.hidden;
            this.els.moreMenu.hidden = !shouldOpen;
            this.els.moreBtn.setAttribute('aria-expanded', String(shouldOpen));
        }

        sendTypedVoiceMessage() {
            if (!this.els.textInput) return;
            const text = String(this.els.textInput.value || '').trim();
            if (!text) return;

            this.els.textInput.value = '';
            if (this.els.textSendBtn) {
                this.els.textSendBtn.hidden = true;
            }
            this._toggleMoreMenu(false);

            // If connected to Gemini Live, send directly over realtimeInput.text so Gemini replies in live voice
            if (this.isConnected && this.isSetupComplete && this.ws && this.ws.readyState === WebSocket.OPEN) {
                this.interruptPlayback(false);
                this._clearVadResponseTimeout();
                this._resetVadUtterance();
                this.vadAwaitingResponse = true;

                this._createTranscriptRow('user', text);
                this._persistAndMirrorTurn('user', text);
                this._sendWsJson({
                    realtimeInput: {
                        text: text,
                    },
                });
                this._setState('processing', 'Thinking...', 'Preparing your voice reply...');
                this.vadResponseTimeout = setTimeout(() => {
                    this.vadResponseTimeout = null;
                    if (this.vadAwaitingResponse && this.isConnected && this.pendingToolIds.size === 0 && !this.isWorkletPlaying && this.activeAudioSources.size === 0) {
                        this.vadAwaitingResponse = false;
                        if (!this.isMicMuted) {
                            this._setState('listening', 'Listening...', 'Speak or type anytime');
                        }
                    }
                }, 12000);
                return;
            }

            // If voice session is idle/disconnected, switch cleanly to Text Mode and send via standard chatbot
            this.switchToTextMode();
            const chatInput = document.getElementById('sfbcChatInput');
            if (chatInput) {
                chatInput.value = text;
                if (typeof window.sfbcSendMessage === 'function') {
                    window.sfbcSendMessage();
                }
            }
        }

        _setWorkletMuted(muted) {
            if (this.captureWorklet && this.captureWorklet.port) {
                try {
                    this.captureWorklet.port.postMessage({ type: 'mute', value: Boolean(muted) });
                } catch (e) {}
            }
        }

        _applySpeakerGain() {
            if (!this.playbackGain || !this.playbackCtx) return;
            const target = this.isSpeakerMuted ? 0 : this.speakerVolume;
            try {
                this.playbackGain.gain.setTargetAtTime(target, this.playbackCtx.currentTime, 0.02);
            } catch (e) {
                this.playbackGain.gain.value = target;
            }
        }

        _startAudioMeterLoop() {
            this._stopAudioMeterLoop();
            const micBins = new Uint8Array(128);
            const spkBins = new Uint8Array(128);

            const sample = () => {
                if (!this.isOpen) return;

                if (this.orb) {
                    let analyser = null;
                    let bins = null;
                    if (this.state === 'speaking' && this.playbackAnalyser && !this.isPlaybackPaused) {
                        analyser = this.playbackAnalyser;
                        bins = spkBins;
                    } else if (this.state === 'listening' && this.captureAnalyser && !this.isMicMuted) {
                        analyser = this.captureAnalyser;
                        bins = micBins;
                    }

                    if (analyser && bins) {
                        analyser.getByteFrequencyData(bins);
                        let sum = 0;
                        const bands = [0, 0, 0, 0, 0];
                        const bandSize = Math.floor(bins.length / 5);
                        for (let b = 0; b < 5; b++) {
                            let bSum = 0;
                            const start = b * bandSize;
                            const end = start + bandSize;
                            for (let i = start; i < end; i++) {
                                bSum += bins[i];
                                sum += bins[i];
                            }
                            bands[b] = Math.min(1, (bSum / (bandSize * 255)) * 2.1);
                        }
                        const avg = Math.min(1, (sum / (bins.length * 255)) * 2.4);
                        this.orb.setAudioMetrics(avg, bands);
                    } else {
                        this.orb.setAudioMetrics(0);
                    }
                }

                this.meterRafId = requestAnimationFrame(sample);
            };

            this.meterRafId = requestAnimationFrame(sample);
        }

        _stopAudioMeterLoop() {
            if (this.meterRafId !== null) {
                cancelAnimationFrame(this.meterRafId);
                this.meterRafId = null;
            }
        }

        _clearMuteIdleTimer() {
            if (this.muteIdleTimer) {
                clearTimeout(this.muteIdleTimer);
                this.muteIdleTimer = null;
            }
        }

        _cleanupWebSocketOnly() {
            this._clearSetupTimeout();
            this._resetVadState();
            this.intentionalClose = true;
            this.isConnected = false;
            this.isSetupComplete = false;
            this.pendingToolIds.clear();
            this.cancelledToolIds.clear();
            this.interruptPlayback(false);

            if (this.ws) {
                try {
                    if (this.ws.readyState === WebSocket.OPEN) {
                        this._sendWsJson({ realtimeInput: { audioStreamEnd: true } });
                    }
                    this.ws.close(1000, 'client_closed');
                } catch (e) {}
                this.ws = null;
            }
        }

        _cleanupAudioOnly() {
            this._stopAudioMeterLoop();
            this._clearMuteIdleTimer();
            this.interruptPlayback(false);

            if (this.captureWorklet) {
                try { this.captureWorklet.disconnect(); } catch (e) {}
                this.captureWorklet = null;
            }
            if (this.captureScriptNode) {
                try { this.captureScriptNode.disconnect(); } catch (e) {}
                this.captureScriptNode = null;
            }
            if (this.captureAnalyser) {
                try { this.captureAnalyser.disconnect(); } catch (e) {}
                this.captureAnalyser = null;
            }
            if (this.captureSource) {
                try { this.captureSource.disconnect(); } catch (e) {}
                this.captureSource = null;
            }
            if (this.captureSilentGain) {
                try { this.captureSilentGain.disconnect(); } catch (e) {}
                this.captureSilentGain = null;
            }
            if (this.mediaStream) {
                this.mediaStream.getTracks().forEach((track) => {
                    try { track.stop(); } catch (e) {}
                });
                this.mediaStream = null;
            }
            if (this.captureCtx) {
                try { this.captureCtx.close(); } catch (e) {}
                this.captureCtx = null;
            }
            if (this.playbackWorklet) {
                try { this.playbackWorklet.disconnect(); } catch (e) {}
                this.playbackWorklet = null;
            }
            this.isWorkletPlaying = false;
            if (this.playbackGain) {
                try { this.playbackGain.disconnect(); } catch (e) {}
                this.playbackGain = null;
            }
            if (this.playbackTone) {
                this.playbackTone.disconnect();
                this.playbackTone = null;
            }
            if (this.playbackAnalyser) {
                try { this.playbackAnalyser.disconnect(); } catch (e) {}
                this.playbackAnalyser = null;
            }
            if (this.playbackCtx) {
                try { this.playbackCtx.close(); } catch (e) {}
                this.playbackCtx = null;
            }
            this.isPlaybackPaused = false;
        }

        _cleanupSession(notifyBackend = true, useBeacon = false) {
            const hadActive = this.isConnected || Boolean(this.mediaStream);
            this._cleanupWebSocketOnly();
            this._cleanupAudioOnly();
            this.resumptionHandle = null;
            this.pausedDueToMuteTimeout = false;
            this.isMicMuted = false;

            if (notifyBackend && hadActive) {
                this._notifyBackendEnd(useBeacon);
            }
            this._updateControlStates();
        }

        _sendWsJson(obj) {
            if (this.ws && this.ws.readyState === WebSocket.OPEN) {
                this.ws.send(JSON.stringify(obj));
            }
        }

        // ── Live Transcription & Text Mode Sync ─────────────────────────────────

        _updateLiveCaption(text) {
            if (!this.els.liveCaption) return;
            // When full live transcript bubbles are visible above the orb, avoid duplicating long captions below it
            const clean = this.transcriptVisible ? '' : String(text || '').trim();
            this.els.liveCaption.textContent = clean;
            this.els.liveCaption.classList.toggle('has-text', Boolean(clean));
        }

        _appendUserTranscriptChunk(chunk) {
            const clean = String(chunk || '');
            if (!clean) return;
            this.currentUserTranscript += clean;
            this._updateLiveCaption('You: ' + this.currentUserTranscript.trim());

            if (!this.activeUserBubble) {
                this.activeUserBubble = this._createTranscriptRow('user', this.currentUserTranscript.trim());
            } else {
                const body = this.activeUserBubble.querySelector('.sfbc-vt-text');
                if (body) body.textContent = this.currentUserTranscript.trim();
                this._scrollTranscript();
            }
        }

        _finalizeUserTranscript() {
            const text = this.currentUserTranscript.trim();
            this.currentUserTranscript = '';
            this.activeUserBubble = null;
            if (!text) return;

            this._persistAndMirrorTurn('user', text);
        }

        _appendModelTranscriptChunk(chunk) {
            const clean = String(chunk || '');
            if (!clean) return;
            this.currentModelTranscript += clean;
            this._updateLiveCaption(this.currentModelTranscript.trim());

            if (!this.activeModelBubble) {
                this.activeModelBubble = this._createTranscriptRow('model', this.currentModelTranscript.trim());
            } else {
                const body = this.activeModelBubble.querySelector('.sfbc-vt-text');
                if (body) body.textContent = this.currentModelTranscript.trim();
                this._scrollTranscript();
            }
        }

        _finalizeModelTranscript(wasInterrupted) {
            const text = this.currentModelTranscript.trim();
            this.currentModelTranscript = '';
            this.activeModelBubble = null;
            if (!text) return;

            const finalText = wasInterrupted ? (text + ' —') : text;
            this._persistAndMirrorTurn('model', finalText);
        }

        _createTranscriptRow(role, text) {
            if (!this.els.transcriptBox) return null;
            if (this.els.transcriptWrap) {
                this.els.transcriptWrap.classList.remove('is-empty');
            }
            const row = document.createElement('div');
            row.className = 'sfbc-vt-row sfbc-vt-' + role;

            const label = document.createElement('span');
            label.className = 'sfbc-vt-role';
            label.textContent = role === 'user' ? 'You' : 'Santa Fe AI';

            const body = document.createElement('p');
            body.className = 'sfbc-vt-text';
            body.textContent = text;

            row.appendChild(label);
            row.appendChild(body);
            this.els.transcriptBox.appendChild(row);
            this._scrollTranscript();
            return row;
        }

        _appendSystemNotice(text) {
            if (!this.els.transcriptBox) return;
            if (this.els.transcriptWrap) {
                this.els.transcriptWrap.classList.remove('is-empty');
            }
            const note = document.createElement('div');
            note.className = 'sfbc-vt-system';
            note.textContent = text;
            this.els.transcriptBox.appendChild(note);
            this._scrollTranscript();
        }

        _scrollTranscript() {
            if (this.els.transcriptBox) {
                this.els.transcriptBox.scrollTop = this.els.transcriptBox.scrollHeight;
            }
        }

        _renderActionCards(cards) {
            if (!this.els.cardsBar) return;
            this.els.cardsBar.innerHTML = '';

            cards.slice(0, 3).forEach((card) => {
                const safeHref = sanitizeBookingUrl(card.booking_url || 'book');
                if (!safeHref) return;
                const a = document.createElement('a');
                a.className = 'sfbc-voice-card-pill';
                a.href = safeHref;
                a.addEventListener('click', () => {
                    if (typeof window.sfbcTrackBookingClick === 'function') {
                        window.sfbcTrackBookingClick();
                    }
                    this._cleanupSession(true, true);
                });

                const title = document.createElement('span');
                title.className = 'sfbc-voice-card-name';
                title.textContent = String(card.display_name || 'Book Room');

                const price = document.createElement('span');
                price.className = 'sfbc-voice-card-price';
                price.textContent = String(card.price_label || '');

                const cta = document.createElement('span');
                cta.className = 'sfbc-voice-card-cta';
                cta.textContent = 'Book →';

                a.appendChild(title);
                if (price.textContent) a.appendChild(price);
                a.appendChild(cta);
                this.els.cardsBar.appendChild(a);
            });

            this.els.cardsBar.hidden = this.els.cardsBar.children.length === 0;
        }

        async _persistAndMirrorTurn(role, text) {
            let msgId = 0;
            try {
                const body = VOICE_DRIVER === 'laravel'
                    ? { role: role, text: text, language: this.selectedLanguage || null, session_token: this.sessionToken }
                    : { action: 'log_turn', role: role, text: text, language: this.selectedLanguage || null, csrf_token: CSRF_TOKEN };

                const res = await fetch(resolveVoiceApiUrl('/transcript'), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': CSRF_TOKEN,
                    },
                    body: JSON.stringify(body),
                });
                const data = await res.json();
                if (data && data.message_id) {
                    msgId = Number(data.message_id);
                }
                if (data && data.session_token) {
                    this.sessionToken = data.session_token;
                }
            } catch (e) {
                // Keep UI responsive even if background logging fails
            }

            // Mirror finalized turn into Text Mode chat window for seamless mode switching
            if (typeof window.sfbcAppendVoiceTranscript === 'function') {
                window.sfbcAppendVoiceTranscript(role, text, msgId);
            }
        }

        // ── Backend Requests ────────────────────────────────────────────────────

        async _safeParseJson(res) {
            const rawText = await res.text();
            try {
                return JSON.parse(rawText);
            } catch (e) {
                throw new Error('Unable to reach the voice concierge service right now. Please try again or switch to Text Mode.');
            }
        }

        async _requestEphemeralSession(resumptionHandle) {
            const payload = VOICE_DRIVER === 'laravel'
                ? {
                    language: this.selectedLanguage || null,
                    resumption_handle: resumptionHandle || null,
                    session_token: this.sessionToken,
                }
                : {
                    action: 'start_session',
                    language: this.selectedLanguage || null,
                    resumption_handle: resumptionHandle || null,
                    csrf_token: CSRF_TOKEN,
                };

            const res = await fetch(resolveVoiceApiUrl('/session'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': CSRF_TOKEN,
                },
                body: JSON.stringify(payload),
            });
            return this._safeParseJson(res);
        }

        async _callBackendTool(toolName, args) {
            const payload = VOICE_DRIVER === 'laravel'
                ? { name: toolName, args: args }
                : { action: 'execute_tool', name: toolName, args: args, csrf_token: CSRF_TOKEN };

            const res = await fetch(resolveVoiceApiUrl('/tool'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': CSRF_TOKEN,
                },
                body: JSON.stringify(payload),
            });
            return this._safeParseJson(res);
        }

        _notifyBackendEnd(useBeacon = false) {
            const url = resolveVoiceApiUrl('/session/end');
            const payload = VOICE_DRIVER === 'laravel'
                ? { session_token: this.sessionToken }
                : { action: 'end_session', csrf_token: CSRF_TOKEN };
            const serialized = JSON.stringify(payload);

            if (useBeacon && typeof navigator.sendBeacon === 'function') {
                try {
                    const blob = new Blob([serialized], { type: 'application/json' });
                    navigator.sendBeacon(url, blob);
                    return;
                } catch (e) {}
            }

            fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': CSRF_TOKEN,
                },
                body: serialized,
                keepalive: true,
            }).catch(() => {});
        }

        // ── UI State & Error Helpers ────────────────────────────────────────────

        _setState(nextState, label, sublabel) {
            this.state = nextState;
            if (this.panel) {
                this.panel.setAttribute('data-voice-state', nextState);
            }
            if (this.orb) {
                this.orb.setState(nextState);
            }
            if (this.els.statusText && typeof label === 'string') {
                this.els.statusText.textContent = label;
            }
            if (this.els.statusSubtext && typeof sublabel === 'string') {
                this.els.statusSubtext.textContent = sublabel;
            }
            this._updateControlStates();
        }

        _updateControlStates() {
            const active = this.isConnected || this.state === 'connecting';

            if (this.els.startBtn) {
                this.els.startBtn.hidden = active;
            }
            if (this.els.muteBtn) {
                this.els.muteBtn.hidden = !active;
                this.els.muteBtn.setAttribute('aria-pressed', String(this.isMicMuted));
                this.els.muteBtn.classList.toggle('is-muted', this.isMicMuted);
                this.els.muteBtn.title = this.isMicMuted ? 'Unmute microphone' : 'Mute microphone';
                const lbl = this.els.muteBtn.querySelector('.sfbc-ctrl-label');
                if (lbl) lbl.textContent = this.isMicMuted ? 'Unmute' : 'Mute';
            }
            if (this.els.endBtn) {
                this.els.endBtn.disabled = false;
                this.els.endBtn.setAttribute('aria-disabled', 'false');
                this.els.endBtn.title = active ? 'End voice conversation' : 'Close Voice Mode';
                this.els.endBtn.setAttribute('aria-label', active ? 'End voice conversation' : 'Close Voice Mode');
            }
            if (this.els.speakerBtn) {
                this.els.speakerBtn.setAttribute('aria-pressed', String(this.isSpeakerMuted));
                this.els.speakerBtn.classList.toggle('is-muted', this.isSpeakerMuted);
                this.els.speakerBtn.title = this.isSpeakerMuted ? 'Unmute AI voice' : 'Mute AI voice';
            }
            if (this.els.pauseAudioBtn) {
                this.els.pauseAudioBtn.disabled = !active;
                const pauseSpan = this.els.pauseAudioBtn.querySelector('span');
                const pauseText = this.isPlaybackPaused ? 'Resume Audio' : 'Pause Audio';
                if (pauseSpan) {
                    pauseSpan.textContent = pauseText;
                } else {
                    this.els.pauseAudioBtn.textContent = pauseText;
                }
                this.els.pauseAudioBtn.title = this.isPlaybackPaused ? 'Resume AI voice playback' : 'Pause AI voice playback';
            }
        }

        _handleMicError(err) {
            const name = err && err.name ? err.name : '';
            this._cleanupAudioOnly();

            if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                this._setState('error', 'Microphone permission denied', 'Allow microphone access in your browser settings to talk');
                this._showError(
                    'Microphone access was blocked. Click the lock/site icon next to your browser address bar, allow Microphone for this site, and tap Start Voice — or switch to Text Mode below.'
                );
            } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                this._setState('error', 'No microphone found', 'Connect a microphone or switch to Text Mode');
                this._showError('No microphone device was detected on this device. Please connect a microphone or switch to Text Mode.');
            } else if (name === 'NotReadableError' || name === 'TrackStartError') {
                this._setState('error', 'Microphone in use', 'Another application is currently using your microphone');
                this._showError('Your microphone is currently in use by another app. Close the other app and tap Start Voice.');
            } else {
                this._setState('error', 'Audio setup failed', 'Could not initialize microphone audio');
                this._showError('Could not initialize your microphone (' + (name || 'unknown error') + '). You can continue using Text Mode.');
            }
        }

        _showError(message) {
            if (!this.els.errorBanner || !this.els.errorMsg) return;
            this.els.errorMsg.textContent = message;
            this.els.errorBanner.hidden = false;
        }

        _hideError() {
            if (this.els.errorBanner) {
                this.els.errorBanner.hidden = true;
            }
        }
    }

    function bootVoiceAssistant() {
        if (!window.sfbcVoiceAssistant) {
            window.sfbcVoiceAssistant = new SfbcVoiceAssistant();
        }
        window.sfbcOpenVoiceMode = function (autoStart = true) {
            if (window.sfbcVoiceAssistant) {
                window.sfbcVoiceAssistant.openModal(autoStart);
            }
        };
        window.sfbcSyncLanguageToVoice = function (lang) {
            if (window.sfbcVoiceAssistant) {
                window.sfbcVoiceAssistant.setLanguage(lang, false);
            }
        };
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootVoiceAssistant);
    } else {
        bootVoiceAssistant();
    }
})();
