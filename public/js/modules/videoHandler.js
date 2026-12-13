/**
 * Módulo de manejo de video con barra de controles estilo HTML5 nativo,
 * telemetría de interacciones (play, pause, stop, rewind, forward)
 * y monitoreo de buffering / errores de red.
 */
const VideoHandler = {
    SEEK_STEP_SECONDS: 10,
    stylesInjected: false,

    ICONS: {
        play: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>',
        pause: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>',
        stop: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="1.5"/></svg>',
        rewind: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M11 18V6l-8.5 6 8.5 6zm.5-6 8.5 6V6l-8.5 6z"/></svg>',
        forward: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M4 18l8.5-6L4 6v12zm9-12v12l8.5-6L13 6z"/></svg>',
        volumeHigh: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M3 9v6h4l5 5V4L7 9H3zm13.5 3c0-1.77-1.02-3.29-2.5-4.03v8.05c1.48-.73 2.5-2.25 2.5-4.02zM14 3.23v2.06c2.89.86 5 3.54 5 6.71s-2.11 5.85-5 6.71v2.06c4.01-.91 7-4.49 7-8.77s-2.99-7.86-7-8.77z"/></svg>',
        volumeMuted: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M16.5 12c0-1.77-1.02-3.29-2.5-4.03v2.21l2.45 2.45c.03-.2.05-.41.05-.63zm2.5 0c0 .94-.2 1.82-.54 2.64l1.51 1.51C20.63 14.91 21 13.5 21 12c0-4.28-2.99-7.86-7-8.77v2.06c2.89.86 5 3.54 5 6.71zM4.27 3 3 4.27 7.73 9H3v6h4l5 5v-6.73l4.25 4.25c-.67.52-1.42.93-2.25 1.18v2.06c1.38-.31 2.63-.95 3.69-1.81L19.73 21 21 19.73l-9-9L4.27 3zM12 4 9.91 6.09 12 8.18V4z"/></svg>',
        fullscreen: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z"/></svg>',
        fullscreenExit: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M5 16h3v3h2v-5H5v2zm3-8H5v2h5V5H8v3zm6 11h2v-3h3v-2h-5v5zm2-11V5h-2v5h5V8h-3z"/></svg>'
    },

    init() {
        this.injectStyles();
        const videos = document.querySelectorAll('video');

        videos.forEach((video, index) => {
            if (video.dataset.eslVideoInitialized === '1') {
                return;
            }
            video.dataset.eslVideoInitialized = '1';

            if (!video.id) {
                video.id = `video-${index}-${Date.now()}`;
            }

            this.mountNativeStyleControls(video);
            this.setupVideoEvents(video);
        });
    },

    injectStyles() {
        if (this.stylesInjected || document.getElementById('esl-native-video-styles')) {
            this.stylesInjected = true;
            return;
        }

        const style = document.createElement('style');
        style.id = 'esl-native-video-styles';
        style.textContent = `
            .esl-video-wrapper {
                position: relative;
                background-color: #000;
                border-radius: 10px;
                overflow: hidden;
                user-select: none;
                outline: none;
            }
            .esl-video-wrapper video {
                width: 100%;
                height: 100%;
                display: block;
                object-fit: contain;
                cursor: pointer;
                background-color: #000;
            }
            .ratio > .esl-video-controls,
            .esl-video-wrapper > .esl-video-controls {
                position: absolute !important;
                top: auto !important;
                bottom: 0 !important;
                left: 0 !important;
                right: 0 !important;
                width: 100% !important;
                height: auto !important;
                z-index: 6;
                padding: 16px 10px 6px 10px;
                background: linear-gradient(to top, rgba(0, 0, 0, 0.82) 0%, rgba(0, 0, 0, 0.45) 68%, rgba(0, 0, 0, 0) 100%);
                transition: opacity 0.22s ease;
                opacity: 1;
            }
            .esl-video-wrapper.esl-controls-idle > .esl-video-controls {
                opacity: 0;
                pointer-events: none;
            }
            .esl-video-wrapper.esl-controls-idle {
                cursor: none;
            }
            .esl-video-seek-row {
                display: flex;
                align-items: center;
                width: 100%;
                padding: 0 2px;
                margin-bottom: 4px;
            }
            .esl-video-seek {
                -webkit-appearance: none;
                appearance: none;
                width: 100%;
                height: 4px;
                border-radius: 2px;
                background: linear-gradient(to right, #ffffff var(--esl-progress, 0%), rgba(255, 255, 255, 0.3) var(--esl-progress, 0%));
                outline: none;
                cursor: pointer;
                transition: height 0.12s ease;
                margin: 0;
            }
            .esl-video-seek:hover {
                height: 6px;
            }
            .esl-video-seek::-webkit-slider-thumb {
                -webkit-appearance: none;
                appearance: none;
                width: 12px;
                height: 12px;
                border-radius: 50%;
                background: #ffffff;
                cursor: pointer;
                box-shadow: 0 0 4px rgba(0, 0, 0, 0.5);
                transform: scale(0.85);
                transition: transform 0.12s ease;
            }
            .esl-video-seek:hover::-webkit-slider-thumb {
                transform: scale(1.08);
            }
            .esl-video-seek::-moz-range-thumb {
                width: 12px;
                height: 12px;
                border: none;
                border-radius: 50%;
                background: #ffffff;
                cursor: pointer;
                box-shadow: 0 0 4px rgba(0, 0, 0, 0.5);
            }
            .esl-video-bar-row {
                display: flex;
                align-items: center;
                gap: 2px;
                min-height: 32px;
                color: #ffffff;
                font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            }
            .esl-video-btn {
                width: 30px;
                height: 30px;
                border: none;
                border-radius: 50%;
                background: transparent;
                color: #ffffff;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 0;
                cursor: pointer;
                flex-shrink: 0;
                transition: background-color 0.15s ease, transform 0.1s ease;
            }
            .esl-video-btn:hover {
                background-color: rgba(255, 255, 255, 0.16);
            }
            .esl-video-btn:active {
                transform: scale(0.93);
            }
            .esl-video-btn:focus-visible {
                outline: 2px solid rgba(255, 255, 255, 0.8);
                outline-offset: 1px;
            }
            .esl-video-time {
                font-size: 12px;
                line-height: 1;
                color: rgba(255, 255, 255, 0.92);
                font-variant-numeric: tabular-nums;
                margin-left: 6px;
                white-space: nowrap;
            }
            .esl-video-spacer {
                flex: 1 1 auto;
            }
            .esl-video-volume-group {
                display: inline-flex;
                align-items: center;
                gap: 4px;
            }
            .esl-video-volume {
                -webkit-appearance: none;
                appearance: none;
                width: 52px;
                height: 3px;
                border-radius: 2px;
                background: linear-gradient(to right, #ffffff var(--esl-vol, 100%), rgba(255, 255, 255, 0.3) var(--esl-vol, 100%));
                cursor: pointer;
                outline: none;
            }
            .esl-video-volume::-webkit-slider-thumb {
                -webkit-appearance: none;
                appearance: none;
                width: 10px;
                height: 10px;
                border-radius: 50%;
                background: #ffffff;
                cursor: pointer;
            }
            .esl-video-volume::-moz-range-thumb {
                width: 10px;
                height: 10px;
                border: none;
                border-radius: 50%;
                background: #ffffff;
                cursor: pointer;
            }
            @media (max-width: 480px) {
                .esl-video-volume {
                    display: none;
                }
            }
        `;
        document.head.appendChild(style);
        this.stylesInjected = true;
    },

    formatMediaTime(seconds) {
        if (!Number.isFinite(seconds) || seconds < 0) {
            return '0:00';
        }
        const total = Math.floor(seconds);
        const h = Math.floor(total / 3600);
        const m = Math.floor((total % 3600) / 60);
        const s = total % 60;
        if (h > 0) {
            return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
        }
        return `${m}:${String(s).padStart(2, '0')}`;
    },

    mountNativeStyleControls(video) {
        let wrapper = video.closest('.esl-video-wrapper');
        if (!wrapper) {
            wrapper = video.parentElement;
            if (wrapper) {
                wrapper.classList.add('esl-video-wrapper');
            }
        }
        if (!wrapper) {
            return;
        }

        wrapper.setAttribute('tabindex', '0');

        // Retirar controles nativos del navegador solo tras montar nuestra barra estilo HTML5
        video.removeAttribute('controls');

        const controls = document.createElement('div');
        controls.className = 'esl-video-controls';
        controls.innerHTML = `
            <div class="esl-video-seek-row">
                <input type="range" class="esl-video-seek" min="0" max="100" step="0.1" value="0" aria-label="Seek video">
            </div>
            <div class="esl-video-bar-row">
                <button type="button" class="esl-video-btn esl-btn-play" title="Play" aria-label="Play">${this.ICONS.play}</button>
                <button type="button" class="esl-video-btn esl-btn-stop" title="Stop" aria-label="Stop">${this.ICONS.stop}</button>
                <button type="button" class="esl-video-btn esl-btn-rewind" title="Rewind 10s" aria-label="Rewind 10 seconds">${this.ICONS.rewind}</button>
                <button type="button" class="esl-video-btn esl-btn-forward" title="Forward 10s" aria-label="Forward 10 seconds">${this.ICONS.forward}</button>
                <span class="esl-video-time">0:00 / 0:00</span>
                <span class="esl-video-spacer"></span>
                <div class="esl-video-volume-group">
                    <button type="button" class="esl-video-btn esl-btn-mute" title="Mute" aria-label="Mute">${this.ICONS.volumeHigh}</button>
                    <input type="range" class="esl-video-volume" min="0" max="1" step="0.05" value="1" aria-label="Volume">
                </div>
                <button type="button" class="esl-video-btn esl-btn-fullscreen" title="Fullscreen" aria-label="Fullscreen">${this.ICONS.fullscreen}</button>
            </div>
        `;
        wrapper.appendChild(controls);

        const playBtn = controls.querySelector('.esl-btn-play');
        const stopBtn = controls.querySelector('.esl-btn-stop');
        const rewindBtn = controls.querySelector('.esl-btn-rewind');
        const forwardBtn = controls.querySelector('.esl-btn-forward');
        const seekInput = controls.querySelector('.esl-video-seek');
        const timeLabel = controls.querySelector('.esl-video-time');
        const muteBtn = controls.querySelector('.esl-btn-mute');
        const volumeInput = controls.querySelector('.esl-video-volume');
        const fullscreenBtn = controls.querySelector('.esl-btn-fullscreen');

        let suppressNativePlayPauseUntil = 0;
        let suppressNativeSeekUntil = 0;
        let isScrubbing = false;
        let scrubStartTime = 0;
        let lastKnownTime = 0;
        let idleTimer = null;

        const resetIdleTimer = () => {
            wrapper.classList.remove('esl-controls-idle');
            if (idleTimer) {
                clearTimeout(idleTimer);
                idleTimer = null;
            }
            if (!video.paused && !video.ended && !isScrubbing) {
                idleTimer = setTimeout(() => {
                    if (!video.paused && !video.ended && !isScrubbing) {
                        wrapper.classList.add('esl-controls-idle');
                    }
                }, 2400);
            }
        };

        const syncPlayPauseUI = () => {
            const isPaused = video.paused || video.ended;
            playBtn.innerHTML = isPaused ? this.ICONS.play : this.ICONS.pause;
            playBtn.title = isPaused ? 'Play' : 'Pause';
            playBtn.setAttribute('aria-label', isPaused ? 'Play' : 'Pause');
            resetIdleTimer();
        };

        const syncTimeUI = () => {
            const duration = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : 0;
            const current = Number.isFinite(video.currentTime) ? video.currentTime : 0;

            if (!isScrubbing) {
                seekInput.max = duration > 0 ? String(duration) : '100';
                seekInput.value = duration > 0 ? String(current) : '0';
                const pct = duration > 0 ? Math.min(100, Math.max(0, (current / duration) * 100)) : 0;
                seekInput.style.setProperty('--esl-progress', `${pct}%`);
                lastKnownTime = current;
            }

            timeLabel.textContent = `${this.formatMediaTime(current)} / ${this.formatMediaTime(duration)}`;
        };

        const syncVolumeUI = () => {
            const effectiveVol = video.muted ? 0 : video.volume;
            volumeInput.value = String(effectiveVol);
            volumeInput.style.setProperty('--esl-vol', `${Math.round(effectiveVol * 100)}%`);
            muteBtn.innerHTML = (video.muted || effectiveVol === 0) ? this.ICONS.volumeMuted : this.ICONS.volumeHigh;
            muteBtn.title = (video.muted || effectiveVol === 0) ? 'Unmute' : 'Mute';
        };

        const triggerPlayPause = () => {
            const current = Number.isFinite(video.currentTime) ? video.currentTime : 0;
            suppressNativePlayPauseUntil = Date.now() + 400;

            if (video.paused || video.ended) {
                const playPromise = video.play();
                this.recordVideoAction(video, wrapper, 'play', current, current);
                if (playPromise && typeof playPromise.catch === 'function') {
                    playPromise.catch(() => {});
                }
            } else {
                video.pause();
                this.recordVideoAction(video, wrapper, 'pause', current, current);
            }
            syncPlayPauseUI();
        };

        const triggerStop = () => {
            const fromTime = Number.isFinite(video.currentTime) ? video.currentTime : 0;
            suppressNativePlayPauseUntil = Date.now() + 500;
            suppressNativeSeekUntil = Date.now() + 500;

            video.pause();
            try {
                video.currentTime = 0;
            } catch (e) {}

            lastKnownTime = 0;
            this.recordVideoAction(video, wrapper, 'stop', fromTime, 0);
            syncPlayPauseUI();
            syncTimeUI();
        };

        const triggerStepSeek = (direction) => {
            const fromTime = Number.isFinite(video.currentTime) ? video.currentTime : 0;
            const duration = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : null;
            let toTime = direction < 0
                ? Math.max(0, fromTime - this.SEEK_STEP_SECONDS)
                : (duration !== null ? Math.min(duration, fromTime + this.SEEK_STEP_SECONDS) : fromTime + this.SEEK_STEP_SECONDS);

            suppressNativeSeekUntil = Date.now() + 500;
            suppressNativePlayPauseUntil = Date.now() + 350;

            try {
                video.currentTime = toTime;
            } catch (e) {}

            lastKnownTime = toTime;
            this.recordVideoAction(video, wrapper, direction < 0 ? 'rewind' : 'forward', fromTime, toTime);
            syncTimeUI();
            resetIdleTimer();
        };

        // Botones de control
        playBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            triggerPlayPause();
        });

        stopBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            triggerStop();
        });

        rewindBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            triggerStepSeek(-1);
        });

        forwardBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            triggerStepSeek(1);
        });

        // Clic directo sobre la superficie del video = Play / Pause (igual que HTML5 nativo)
        video.addEventListener('click', () => {
            triggerPlayPause();
        });

        // Barra de progreso / scrubbing
        const beginScrub = () => {
            if (!isScrubbing) {
                isScrubbing = true;
                scrubStartTime = Number.isFinite(video.currentTime) ? video.currentTime : lastKnownTime;
            }
        };

        seekInput.addEventListener('pointerdown', beginScrub);
        seekInput.addEventListener('mousedown', beginScrub);
        seekInput.addEventListener('touchstart', beginScrub, { passive: true });

        seekInput.addEventListener('input', () => {
            beginScrub();
            const duration = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : 0;
            const target = parseFloat(seekInput.value) || 0;
            const pct = duration > 0 ? Math.min(100, Math.max(0, (target / duration) * 100)) : 0;
            seekInput.style.setProperty('--esl-progress', `${pct}%`);
            timeLabel.textContent = `${this.formatMediaTime(target)} / ${this.formatMediaTime(duration)}`;
        });

        seekInput.addEventListener('change', () => {
            const toTime = parseFloat(seekInput.value) || 0;
            const fromTime = isScrubbing ? scrubStartTime : lastKnownTime;
            isScrubbing = false;

            suppressNativeSeekUntil = Date.now() + 500;
            suppressNativePlayPauseUntil = Date.now() + 350;

            try {
                video.currentTime = toTime;
            } catch (e) {}

            const delta = toTime - fromTime;
            if (delta <= -1.0) {
                this.recordVideoAction(video, wrapper, 'rewind', fromTime, toTime);
            } else if (delta >= 1.0) {
                this.recordVideoAction(video, wrapper, 'forward', fromTime, toTime);
            }

            lastKnownTime = toTime;
            syncTimeUI();
            resetIdleTimer();
        });

        // Volumen y Mute
        muteBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            video.muted = !video.muted;
            syncVolumeUI();
        });

        volumeInput.addEventListener('input', (e) => {
            e.stopPropagation();
            const val = parseFloat(volumeInput.value);
            video.volume = Number.isFinite(val) ? Math.min(1, Math.max(0, val)) : 1;
            if (video.volume > 0 && video.muted) {
                video.muted = false;
            }
            syncVolumeUI();
        });

        // Pantalla completa sobre el wrapper para conservar los controles personalizados
        fullscreenBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            if (!document.fullscreenElement) {
                if (wrapper.requestFullscreen) {
                    wrapper.requestFullscreen().catch(() => {});
                } else if (video.webkitEnterFullscreen) {
                    video.webkitEnterFullscreen();
                }
            } else if (document.exitFullscreen) {
                document.exitFullscreen().catch(() => {});
            }
        });

        document.addEventListener('fullscreenchange', () => {
            const isFs = document.fullscreenElement === wrapper;
            fullscreenBtn.innerHTML = isFs ? this.ICONS.fullscreenExit : this.ICONS.fullscreen;
            fullscreenBtn.title = isFs ? 'Exit fullscreen' : 'Fullscreen';
        });

        // Atajos de teclado estándar sobre el reproductor enfocado
        wrapper.addEventListener('keydown', (e) => {
            if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA')) {
                return;
            }
            if (e.code === 'Space' || e.key === ' ') {
                e.preventDefault();
                triggerPlayPause();
            } else if (e.code === 'ArrowLeft') {
                e.preventDefault();
                triggerStepSeek(-1);
            } else if (e.code === 'ArrowRight') {
                e.preventDefault();
                triggerStepSeek(1);
            }
        });

        // Auto-hide en reproducción
        wrapper.addEventListener('mousemove', resetIdleTimer);
        wrapper.addEventListener('mouseenter', resetIdleTimer);
        wrapper.addEventListener('focusin', resetIdleTimer);
        wrapper.addEventListener('mouseleave', () => {
            if (!video.paused && !video.ended && !isScrubbing) {
                wrapper.classList.add('esl-controls-idle');
            }
        });

        // Respaldo de eventos nativos (ej. teclas multimedia del sistema o fin del video)
        video.addEventListener('play', () => {
            syncPlayPauseUI();
            if (Date.now() > suppressNativePlayPauseUntil && !isScrubbing) {
                const current = Number.isFinite(video.currentTime) ? video.currentTime : 0;
                this.recordVideoAction(video, wrapper, 'play', current, current);
            }
        });

        video.addEventListener('pause', () => {
            syncPlayPauseUI();
            const nearEnd = Number.isFinite(video.duration) && video.duration > 0 && Math.abs(video.currentTime - video.duration) < 0.25;
            if (video.ended || nearEnd || isScrubbing || Date.now() <= suppressNativePlayPauseUntil) {
                return;
            }
            const current = Number.isFinite(video.currentTime) ? video.currentTime : 0;
            this.recordVideoAction(video, wrapper, 'pause', current, current);
        });

        video.addEventListener('ended', () => {
            suppressNativePlayPauseUntil = Date.now() + 400;
            const endPos = Number.isFinite(video.duration) ? video.duration : lastKnownTime;
            this.recordVideoAction(video, wrapper, 'stop', endPos, endPos);
            syncPlayPauseUI();
        });

        video.addEventListener('seeked', () => {
            if (isScrubbing || Date.now() <= suppressNativeSeekUntil) {
                return;
            }
            const toTime = Number.isFinite(video.currentTime) ? video.currentTime : 0;
            const delta = toTime - lastKnownTime;
            if (delta <= -1.0) {
                this.recordVideoAction(video, wrapper, 'rewind', lastKnownTime, toTime);
            } else if (delta >= 1.0) {
                this.recordVideoAction(video, wrapper, 'forward', lastKnownTime, toTime);
            }
            lastKnownTime = toTime;
            syncTimeUI();
        });

        video.addEventListener('loadedmetadata', syncTimeUI);
        video.addEventListener('durationchange', syncTimeUI);
        video.addEventListener('timeupdate', syncTimeUI);
        video.addEventListener('volumechange', syncVolumeUI);

        syncPlayPauseUI();
        syncTimeUI();
        syncVolumeUI();
    },

    recordVideoAction(video, wrapper, actionType, fromSeconds, toSeconds) {
        const videoTarget = (wrapper && wrapper.dataset.videoTarget) ? wrapper.dataset.videoTarget : 'unit';
        const explicitExerciseId = (wrapper && wrapper.dataset.exerciseId) ? parseInt(wrapper.dataset.exerciseId, 10) : null;

        if (window.InteractionTracker && typeof window.InteractionTracker.recordVideoEvent === 'function') {
            window.InteractionTracker.recordVideoEvent(actionType, fromSeconds, toSeconds, {
                video_id: video.id,
                video_target: videoTarget,
                exercise_id: explicitExerciseId
            });
        }
    },

    /**
     * Configura eventos de red / buffering para un video específico
     */
    setupVideoEvents(video) {
        const videoId = video.id;
        let bufferingCount = 0;
        let bufferingStartTime = null;
        let errorCount = 0;

        const statusContainer = this.createStatusContainer(videoId);
        const wrapper = video.closest('.esl-video-wrapper') || video.parentElement;
        if (wrapper && wrapper.parentElement) {
            wrapper.insertAdjacentElement('afterend', statusContainer);
        } else if (video.parentElement) {
            video.parentElement.appendChild(statusContainer);
        }

        video.addEventListener('waiting', () => {
            bufferingCount++;
            bufferingStartTime = Date.now();

            this.showBufferingStatus(videoId, statusContainer, bufferingCount);
            this.logVideoEvent(video, 'waiting', {
                bufferingCount,
                currentTime: video.currentTime,
                readyState: video.readyState,
                networkState: video.networkState
            });
        });

        video.addEventListener('canplay', () => {
            if (bufferingStartTime) {
                const bufferingDuration = Date.now() - bufferingStartTime;
                this.hideBufferingStatus(videoId, statusContainer);
                this.logVideoEvent(video, 'canplay', {
                    bufferingDuration,
                    bufferingCount
                });
                bufferingStartTime = null;
            }
        });

        video.addEventListener('canplaythrough', () => {
            this.hideBufferingStatus(videoId, statusContainer);
        });

        video.addEventListener('stalled', () => {
            this.showBufferingStatus(videoId, statusContainer, bufferingCount, true);
            this.logVideoEvent(video, 'stalled', {
                currentTime: video.currentTime,
                readyState: video.readyState,
                networkState: video.networkState,
                buffered: this.getBufferedRanges(video)
            });
        });

        video.addEventListener('progress', () => {
            const bufferedPercent = this.calculateBufferedPercent(video);
            if (bufferingStartTime) {
                this.updateBufferingStatus(videoId, statusContainer, bufferedPercent);
            }
        });

        video.addEventListener('error', () => {
            errorCount++;
            const errorInfo = this.getVideoErrorInfo(video);
            this.showErrorStatus(videoId, statusContainer, errorInfo);
            this.logVideoEvent(video, 'error', {
                error: errorInfo,
                errorCount,
                currentTime: video.currentTime,
                readyState: video.readyState,
                networkState: video.networkState
            });
        });
    },

    createStatusContainer(videoId) {
        const container = document.createElement('div');
        container.id = `video-status-${videoId}`;
        container.className = 'video-status-container mt-2';
        container.style.display = 'none';
        return container;
    },

    showBufferingStatus(videoId, container, count, isStalled = false) {
        container.innerHTML = `
            <div class="alert alert-warning alert-dismissible fade show py-2" role="alert">
                <strong>${isStalled ? '⚠️ Conexión lenta detectada' : '⏳ Cargando video...'}</strong>
                <p class="mb-0 small">
                    ${isStalled
                        ? 'El video se ha detenido por problemas de conexión. Verifica tu conexión a internet.'
                        : 'El video está cargando. Esto puede deberse a una conexión lenta.'}
                    ${count > 1 ? `<br><small>Buffering detectado ${count} veces.</small>` : ''}
                </p>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        `;
        container.style.display = 'block';
    },

    updateBufferingStatus(videoId, container, bufferedPercent) {
        const alert = container.querySelector('.alert');
        if (alert) {
            const small = alert.querySelector('small');
            if (small) {
                small.textContent = `Buffering... ${Math.round(bufferedPercent)}% cargado`;
            }
        }
    },

    hideBufferingStatus(videoId, container) {
        container.style.display = 'none';
        container.innerHTML = '';
    },

    showErrorStatus(videoId, container, errorInfo) {
        container.innerHTML = `
            <div class="alert alert-danger alert-dismissible fade show py-2" role="alert">
                <strong>❌ Error al cargar el video</strong>
                <p class="mb-0 small">
                    ${errorInfo.message}
                    ${errorInfo.suggestion ? `<br><strong>Sugerencia:</strong> ${errorInfo.suggestion}` : ''}
                </p>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        `;
        container.style.display = 'block';
    },

    getVideoErrorInfo(video) {
        const error = video.error;
        let message = 'No se pudo cargar el video.';
        let suggestion = '';

        if (error) {
            switch (error.code) {
                case error.MEDIA_ERR_ABORTED:
                    message = 'La carga del video fue cancelada.';
                    suggestion = 'Intenta recargar la página o verifica tu conexión a internet.';
                    break;
                case error.MEDIA_ERR_NETWORK:
                    message = 'Error de red al intentar cargar el video.';
                    suggestion = 'Verifica tu conexión a internet y vuelve a intentar.';
                    break;
                case error.MEDIA_ERR_DECODE:
                    message = 'Error al decodificar el video.';
                    suggestion = 'El archivo de video puede estar corrupto o en un formato no compatible.';
                    break;
                case error.MEDIA_ERR_SRC_NOT_SUPPORTED:
                    message = 'El formato de video no es compatible.';
                    suggestion = 'Contacta al administrador para verificar el formato del video.';
                    break;
                default:
                    message = 'Error desconocido al cargar el video.';
                    suggestion = 'Intenta recargar la página.';
            }
        }

        return { message, suggestion };
    },

    getBufferedRanges(video) {
        const buffered = [];
        if (video.buffered && video.buffered.length > 0) {
            for (let i = 0; i < video.buffered.length; i++) {
                buffered.push({
                    start: video.buffered.start(i),
                    end: video.buffered.end(i)
                });
            }
        }
        return buffered;
    },

    calculateBufferedPercent(video) {
        if (!video.duration || video.duration === 0) return 0;

        let bufferedEnd = 0;
        if (video.buffered && video.buffered.length > 0) {
            bufferedEnd = video.buffered.end(video.buffered.length - 1);
        }

        return (bufferedEnd / video.duration) * 100;
    },

    logVideoEvent(video, eventType, data) {
        if (eventType === 'error' || eventType === 'stalled') {
            console.warn(`[VideoHandler] ${eventType} (${video.id}):`, data);
        }
    }
};

if (typeof module !== 'undefined' && module.exports) {
    module.exports = VideoHandler;
}
