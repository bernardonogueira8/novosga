/* global Vue */
(function () {
    'use strict';

    const RECONNECT_DELAY = 5000;
    const SSE_MAX_RETRIES = 3;
    const POLL_INTERVAL = 8000;
    const SSE_RETRY_FROM_POLL = 60000;
    const MAX_HISTORY = 5;

    const DEFAULTS = {
        pageBgColorNormal: '#F8FAFC',
        pageFontColorNormal: '#0F172A',
        pageBgColorPriority: '#FEF2F2',
        pageFontColorPriority: '#7F1D1D',
        featuredFontColorNormal: '#0F172A',
        featuredFontColorPriority: '#991B1B',
        accentColorNormal: '#0369A1',
        accentColorPriority: '#B91C1C',
        sidebarBgColorNormal: '#EFF4F9',
        sidebarFontColorNormal: '#0F172A',
        sidebarBgColorPriority: '#EFF4F9',
        sidebarFontColorPriority: '#0F172A',
        historyFontColorNormal: '#0F172A',
        historyFontColorPriority: '#B91C1C',
        footerBgColorNormal: '#FFFFFF',
        footerFontColorNormal: '#0F172A',
        footerBgColorPriority: '#FFFFFF',
        footerFontColorPriority: '#0F172A',
        clockBgColorNormal: '#E2ECF5',
        clockFontColorNormal: '#0F172A',
        clockBgColorPriority: '#E2ECF5',
        clockFontColorPriority: '#0F172A',
    };

    const DEFAULT_NOTICES = [
        {
            tag: 'Saúde Preventiva',
            title: 'Mantenha sua caderneta de vacinação atualizada',
            body: 'Vacinas salvam vidas. Procure a sala de vacinação da unidade com documento com foto e CPF.',
        },
        {
            tag: 'Atendimento Preferencial',
            title: 'Prioridade garantida por lei',
            body: 'Gestantes, lactantes, idosos, pessoas com deficiência e com crianças de colo têm atendimento prioritário.',
        },
        {
            tag: 'Orientação ao Paciente',
            title: 'Tenha seus documentos em mãos',
            body: 'Ao ouvir sua senha ou nome, dirija-se ao local indicado levando documento de identificação e CPF.',
        },
    ];

    const DEMO_TICKETS = [
        { id: 90001, senha: 'CC012', siglaSenha: 'CC', numeroSenha: 12, local: 'Consultório', numeroLocal: 1, departamento: 'Farmácia CEAF', perfilUsuario: 'Farmacêutico', nomeUsuario: 'Bernardo Nogueira', peso: 0, prioridade: 'Normal', nomeCliente: 'João Carlos Pereira', servico: { id: 1, nome: 'Atendimento CEAF' } },
        { id: 90002, senha: 'PR004', siglaSenha: 'PR', numeroSenha: 4, local: 'Consultório', numeroLocal: 3, departamento: 'Clínica Médica', perfilUsuario: 'Médica', nomeUsuario: 'Helena Costa', peso: 1, prioridade: 'Idoso 60+', nomeCliente: 'Maria Aparecida da Silva', servico: { id: 1, nome: 'Consulta Clínica' } },
        { id: 90003, senha: 'EX018', siglaSenha: 'EX', numeroSenha: 18, local: 'Sala', numeroLocal: 2, departamento: 'Cardiologia', perfilUsuario: 'Enfermeiro', nomeUsuario: 'Rafael Mendes', peso: 0, prioridade: 'Normal', nomeCliente: 'Ana Beatriz Oliveira', servico: { id: 2, nome: 'Exame Cardiológico' } },
        { id: 90004, senha: 'PR005', siglaSenha: 'PR', numeroSenha: 5, local: 'Guichê', numeroLocal: 1, departamento: 'Recepção Central', perfilUsuario: 'Triagem', nomeUsuario: 'Camila Andrade', peso: 2, prioridade: 'Gestante', nomeCliente: 'Camila Ferreira Santos', servico: { id: 1, nome: 'Atendimento CEAF' } },
    ];

    function isDarkHex(hex) {
        if (!hex || typeof hex !== 'string') return false;
        const clean = hex.replace('#', '').trim();
        if (clean.length !== 3 && clean.length !== 6) return false;
        const full = clean.length === 3 ? clean.split('').map((c) => c + c).join('') : clean;
        const r = parseInt(full.substring(0, 2), 16);
        const g = parseInt(full.substring(2, 4), 16);
        const b = parseInt(full.substring(4, 6), 16);
        if (Number.isNaN(r) || Number.isNaN(g) || Number.isNaN(b)) return false;
        return (0.299 * r + 0.587 * g + 0.114 * b) / 255 < 0.5;
    }

    function toYoutubeEmbed(url) {
        if (!url) return '';
        const trimmed = String(url).trim();
        if (trimmed.indexOf('youtube.com/embed/') !== -1) return trimmed;
        let videoId = '';
        const shortMatch = trimmed.match(/youtu\.be\/([a-zA-Z0-9_-]{6,})/);
        const watchMatch = trimmed.match(/[?&]v=([a-zA-Z0-9_-]{6,})/);
        const listMatch = trimmed.match(/[?&]list=([a-zA-Z0-9_-]+)/);
        if (shortMatch) videoId = shortMatch[1];
        else if (watchMatch) videoId = watchMatch[1];

        if (videoId) {
            const playlist = listMatch ? '&list=' + listMatch[1] : '&playlist=' + videoId;
            return 'https://www.youtube.com/embed/' + videoId + '?autoplay=1&mute=1&loop=1&controls=0&rel=0' + playlist;
        }
        if (listMatch) {
            return 'https://www.youtube.com/embed/videoseries?list=' + listMatch[1] + '&autoplay=1&mute=1&loop=1&controls=0';
        }
        return trimmed;
    }

    function speechSingle(text, lang) {
        return new Promise((resolve) => {
            if (!text || typeof window.speechSynthesis === 'undefined') {
                resolve();
                return;
            }
            try {
                const msg = new SpeechSynthesisUtterance(String(text));
                msg.lang = (lang || 'pt_BR').replace('_', '-');
                msg.onend = () => resolve();
                msg.onerror = () => resolve();
                window.speechSynthesis.speak(msg);
            } catch (e) {
                resolve();
            }
        });
    }

    function speechAll(texts, lang) {
        return texts.reduce((chain, text) => chain.then(() => speechSingle(text, lang)), Promise.resolve());
    }

    let configJson = {};
    try {
        const el = document.getElementById('painel-config-json');
        if (el && el.textContent) {
            configJson = JSON.parse(el.textContent);
        }
    } catch (e) {
        console.warn('[painel] config parse:', e);
    }

    let eventSource = null;
    let sseRetries = 0;

    new Vue({
        el: '#app',

        data: {
            config: configJson,
            baseUrl: '',
            publicId: null,
            unidadeId: null,
            mercureUrl: '',
            defaultLogo: '',
            soundBase: '/sound/alert',
            demoMode: false,

            featured: null,
            activeMessage: null,
            history: [],
            messageQueue: [],
            initialized: false,
            isCalling: false,
            isAnimating: false,
            audioBlocked: false,
            connectionStatus: 'connecting',

            clockTime: '00:00',
            clockDate: '',

            // Media state
            defaultNotices: DEFAULT_NOTICES,
            currentSlideIndex: 0,
            currentNoticeIndex: 0,
            iptvStatus: 'idle',
            iptvError: false,
            networkErrors: 0,
            hlsInstance: null,
            mediaTimerId: null,
            iptvRetryTimer: null,
            hlsWaitTimer: null,
            animationTimer: null,
            demoTimer: null,
            demoIndex: 0,
        },

        computed: {
            mediaEnabled() {
                return this.config.mediaEnabled !== false;
            },
            showPatientName() {
                return this.config.showPatientName !== false;
            },
            visibleHistory() {
                return this.history.slice(0, MAX_HISTORY);
            },
            isPriorityActive() {
                return this.isRecordPriority(this.activeMessage);
            },
            priorityLabel() {
                if (this.activeMessage && this.activeMessage.prioridade) {
                    return this.activeMessage.prioridade;
                }
                return this.isPriorityActive ? 'Prioridade' : 'Normal';
            },
            connectionLabel() {
                const labels = {
                    connected: 'Conectado',
                    connecting: 'Conectando...',
                    disconnected: 'Offline (Polling)',
                    demo: 'Modo Demo',
                };
                return labels[this.connectionStatus] || 'Conectando...';
            },
            logoUrl() {
                return (this.config.logo && this.config.logo.trim()) ? this.config.logo.trim() : this.defaultLogo;
            },
            footerText() {
                return this.config.footerText || 'Unidade de Saúde';
            },
            stageBgColor() { return this.color('pageBgColor'); },
            stageFontColor() { return this.color('pageFontColor'); },
            featuredFontColor() { return this.color('featuredFontColor', 'pageFontColor'); },
            activeAccentColor() {
                return this.isPriorityActive ? DEFAULTS.accentColorPriority : DEFAULTS.accentColorNormal;
            },
            priorityBadgeStyle() {
                if (this.isPriorityActive) {
                    return { backgroundColor: '#FEE2E2', color: '#991B1B', borderColor: '#FCA5A5' };
                }
                return { backgroundColor: '#E0F2FE', color: '#0369A1', borderColor: '#BAE6FD' };
            },
            sidebarBgColor() { return this.color('sidebarBgColor'); },
            sidebarFontColor() { return this.color('sidebarFontColor'); },
            isSidebarDark() { return isDarkHex(this.sidebarBgColor); },
            historyFontColorNormal() {
                return this.config.historyFontColorNormal || this.config.sidebarFontColorNormal || DEFAULTS.historyFontColorNormal;
            },
            historyFontColorPriority() {
                return this.config.historyFontColorPriority || DEFAULTS.historyFontColorPriority;
            },
            footerBgColor() { return this.color('footerBgColor'); },
            footerFontColor() { return this.color('footerFontColor'); },
            clockBgColor() { return this.color('clockBgColor'); },
            clockFontColor() { return this.color('clockFontColor'); },

            // Media computed
            effectiveMediaType() {
                const allowed = ['slides', 'video', 'youtube', 'iframe', 'iptv'];
                return allowed.indexOf(this.config.mediaType) !== -1 ? this.config.mediaType : 'slides';
            },
            mediaUrl() {
                return (this.config.mediaUrl || '').trim();
            },
            embedUrl() {
                return this.effectiveMediaType === 'youtube' ? toYoutubeEmbed(this.mediaUrl) : this.mediaUrl;
            },
            slideImages() {
                if (!this.config.mediaSlides) return [];
                return String(this.config.mediaSlides).split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
            },
            currentNotice() {
                return this.defaultNotices[this.currentNoticeIndex] || this.defaultNotices[0];
            },
            effectiveMediaMuted() {
                return this.config.mediaMuted !== false || this.isCalling;
            },
        },

        watch: {
            effectiveMediaMuted() {
                this.syncVideoMuted();
            },
        },

        methods: {
            color(prefix, fallback) {
                const suffix = this.isPriorityActive ? 'Priority' : 'Normal';
                const key = prefix + suffix;
                const fallbackKey = fallback ? fallback + suffix : null;
                return this.config[key]
                    || (fallbackKey && this.config[fallbackKey])
                    || DEFAULTS[key]
                    || (fallbackKey && DEFAULTS[fallbackKey])
                    || '';
            },

            isRecordPriority(rec) {
                return !!(rec && Number(rec.peso || 0) > 0);
            },

            padNum(n, len) {
                return String(n || 0).padStart(len, '0');
            },

            formatLocal(rec) {
                if (!rec) return '';
                const num = rec.numeroLocal ? ' ' + this.padNum(rec.numeroLocal, 2) : '';
                return (rec.local || '') + num;
            },

            formatDestination(rec) {
                if (!rec) return '';
                const local = this.formatLocal(rec).trim();
                const dept = (rec.departamento || '').trim();
                if (dept && local) return dept + ' — ' + local;
                return dept || local;
            },

            formatCaller(rec) {
                if (!rec) return '';
                const perfil = (rec.perfilUsuario || '').trim();
                const nome = (rec.nomeUsuario || '').trim();
                if (perfil && nome) return perfil + ': ' + nome;
                return nome || perfil;
            },

            updateClock() {
                const now = new Date();
                const p = (n) => String(n).padStart(2, '0');
                this.clockTime = p(now.getHours()) + ':' + p(now.getMinutes());
                const locale = (this.config.locale || 'pt_BR').replace('_', '-');
                this.clockDate = now.toLocaleDateString(locale, {
                    weekday: 'short',
                    day: '2-digit',
                    month: 'short',
                }).replace(/\.$/, '');
            },

            dedupeKey(t) {
                return [
                    t.siglaSenha,
                    t.numeroSenha,
                    t.local,
                    t.numeroLocal,
                    t.servico ? t.servico.id : '',
                ].join('|');
            },

            dedupe(records) {
                const seen = new Set();
                return records.filter((t) => {
                    const key = this.dedupeKey(t);
                    if (seen.has(key)) return false;
                    seen.add(key);
                    return true;
                });
            },

            prependToHistory(record, history) {
                const key = this.dedupeKey(record);
                return [record, ...history.filter((t) => this.dedupeKey(t) !== key)].slice(0, MAX_HISTORY);
            },

            enqueueCall(record) {
                if (!record || !record.senha) return;
                this.messageQueue.push(record);
                if (!this.isCalling) {
                    this.processQueue();
                }
            },

            triggerHighlight() {
                if (this.animationTimer) clearTimeout(this.animationTimer);
                this.isAnimating = false;
                this.$nextTick(() => {
                    this.isAnimating = true;
                    this.animationTimer = setTimeout(() => {
                        this.isAnimating = false;
                    }, 2200);
                });
            },

            processQueue() {
                if (this.isCalling || this.messageQueue.length === 0) return;
                this.isCalling = true;
                const current = this.messageQueue.shift();
                this.activeMessage = current;
                this.triggerHighlight();

                const finish = () => {
                    this.isCalling = false;
                    this.processQueue();
                };

                this.playAlertSound()
                    .then(() => {
                        this.audioBlocked = false;
                        if (!this.config.speech) return Promise.resolve();
                        const texts = [];
                        if (this.showPatientName && current.nomeCliente) {
                            texts.push(current.nomeCliente);
                        }
                        texts.push('Senha');
                        String(current.siglaSenha || '').split('').forEach((c) => {
                            if (c.trim()) texts.push(c);
                        });
                        texts.push(String(current.numeroSenha || ''));
                        if (current.local) texts.push(String(current.local));
                        if (current.numeroLocal) texts.push(String(current.numeroLocal));
                        return speechAll(texts, this.config.locale || 'pt_BR');
                    })
                    .catch(() => {
                        this.audioBlocked = true;
                    })
                    .then(finish, finish);
            },

            playAlertSound() {
                return new Promise((resolve, reject) => {
                    const filename = this.config.alert || 'ekiga-vm.wav';
                    const audioEl = new Audio(this.soundBase.replace(/\/$/, '') + '/' + filename);
                    audioEl.onended = () => resolve();
                    audioEl.onerror = () => {
                        this.playFallbackChime().then(resolve, reject);
                    };
                    const p = audioEl.play();
                    if (p && typeof p.catch === 'function') {
                        p.catch((err) => reject(err));
                    }
                });
            },

            playFallbackChime() {
                return new Promise((resolve, reject) => {
                    try {
                        const AudioCtx = window.AudioContext || window.webkitAudioContext;
                        if (!AudioCtx) { resolve(); return; }
                        const ctx = new AudioCtx();
                        const tones = [
                            { freq: 880, start: 0, dur: 0.18, gain: 0.45 },
                            { freq: 660, start: 0.2, dur: 0.28, gain: 0.35 },
                        ];
                        let done = 0;
                        tones.forEach((t) => {
                            const osc = ctx.createOscillator();
                            const env = ctx.createGain();
                            const now = ctx.currentTime;
                            osc.type = 'sine';
                            osc.frequency.setValueAtTime(t.freq, now + t.start);
                            env.gain.setValueAtTime(0, now + t.start);
                            env.gain.linearRampToValueAtTime(t.gain, now + t.start + 0.02);
                            env.gain.setValueAtTime(t.gain, now + t.start + t.dur - 0.06);
                            env.gain.linearRampToValueAtTime(0, now + t.start + t.dur);
                            osc.connect(env);
                            env.connect(ctx.destination);
                            osc.start(now + t.start);
                            osc.stop(now + t.start + t.dur);
                            osc.onended = () => {
                                done += 1;
                                if (done >= tones.length) {
                                    ctx.close();
                                    resolve();
                                }
                            };
                        });
                    } catch (e) {
                        reject(e);
                    }
                });
            },

            unlockAudio() {
                this.playAlertSound()
                    .then(() => { this.audioBlocked = false; })
                    .catch(() => { this.audioBlocked = true; });
            },

            fetchData() {
                fetch(this.baseUrl + '/data')
                    .then((r) => {
                        if (!r.ok) throw new Error('HTTP ' + r.status);
                        return r.json();
                    })
                    .then((data) => {
                        if (!this.initialized) {
                            const deduped = this.dedupe(data);
                            const next = deduped.length ? deduped[0] : null;
                            this.featured = next;
                            this.activeMessage = next;
                            this.history = deduped.slice(1, MAX_HISTORY + 1);
                            this.initialized = true;
                            if (next) this.triggerHighlight();
                        } else {
                            const newRecords = this.featured
                                ? data.filter((t) => t.id > this.featured.id)
                                : data;
                            if (newRecords.length > 0) {
                                newRecords.slice().reverse().forEach((record) => {
                                    if (this.featured && this.dedupeKey(record) !== this.dedupeKey(this.featured)) {
                                        this.history = this.prependToHistory(this.featured, this.history);
                                    }
                                    this.featured = record;
                                    this.enqueueCall(record);
                                });
                            }
                        }
                    })
                    .catch((e) => {
                        console.warn('[painel] fetchData:', e.message);
                    });
            },

            connectSSE() {
                this.disconnectSSE();
                if (!this.mercureUrl) {
                    this.connectionStatus = 'disconnected';
                    this._startPolling();
                    return;
                }
                this.connectionStatus = 'connecting';
                try {
                    const url = new URL(this.mercureUrl, window.location.origin);
                    url.searchParams.append('topic', '/unidades/' + this.unidadeId + '/painel');
                    url.searchParams.append('topic', '/paineis');
                    eventSource = new EventSource(url.toString());
                    eventSource.onopen = () => {
                        sseRetries = 0;
                        this.connectionStatus = 'connected';
                    };
                    eventSource.onmessage = () => {
                        sseRetries = 0;
                        this.connectionStatus = 'connected';
                        this.fetchData();
                    };
                    eventSource.onerror = () => {
                        sseRetries += 1;
                        if (sseRetries >= SSE_MAX_RETRIES) {
                            this.connectionStatus = 'disconnected';
                            this.disconnectSSE();
                            this._startPolling();
                        } else {
                            this.connectionStatus = 'connecting';
                            this.disconnectSSE();
                            this._reconnectTimer = setTimeout(() => this.connectSSE(), RECONNECT_DELAY);
                        }
                    };
                } catch (e) {
                    this.connectionStatus = 'disconnected';
                    this._startPolling();
                }
            },

            _startPolling() {
                this.fetchData();
                this._pollInterval = setInterval(() => this.fetchData(), POLL_INTERVAL);
                this._sseRetryTimer = setTimeout(() => {
                    if (this._pollInterval) {
                        sseRetries = 0;
                        this.connectSSE();
                    }
                }, SSE_RETRY_FROM_POLL);
            },

            disconnectSSE() {
                if (eventSource) { eventSource.close(); eventSource = null; }
                if (this._pollInterval) { clearInterval(this._pollInterval); this._pollInterval = null; }
                if (this._reconnectTimer) { clearTimeout(this._reconnectTimer); this._reconnectTimer = null; }
                if (this._sseRetryTimer) { clearTimeout(this._sseRetryTimer); this._sseRetryTimer = null; }
            },

            // Media rotation & IPTV/HLS
            startMediaTimer() {
                if (this.mediaTimerId) clearInterval(this.mediaTimerId);
                const secs = Math.max(3, Number(this.config.mediaInterval) || 10);
                this.mediaTimerId = setInterval(() => {
                    if (this.slideImages.length > 1) {
                        this.currentSlideIndex = (this.currentSlideIndex + 1) % this.slideImages.length;
                    }
                    this.currentNoticeIndex = (this.currentNoticeIndex + 1) % this.defaultNotices.length;
                }, secs * 1000);
            },

            syncVideoMuted() {
                const video = this.$refs.hlsVideo || this.$refs.directVideo;
                if (video) video.muted = this.effectiveMediaMuted;
            },

            destroyHls() {
                if (this.hlsWaitTimer) { clearTimeout(this.hlsWaitTimer); this.hlsWaitTimer = null; }
                if (this.iptvRetryTimer) { clearTimeout(this.iptvRetryTimer); this.iptvRetryTimer = null; }
                if (this.hlsInstance) {
                    try { this.hlsInstance.destroy(); } catch (e) {}
                    this.hlsInstance = null;
                }
            },

            scheduleIptvRetry() {
                if (this.iptvRetryTimer) clearTimeout(this.iptvRetryTimer);
                this.iptvRetryTimer = setTimeout(() => {
                    if (this.effectiveMediaType === 'iptv' && this.mediaUrl) {
                        this.initHls(0);
                    }
                }, 30000);
            },

            tryPlayVideo(video) {
                if (!video) return;
                video.muted = this.effectiveMediaMuted;
                const p = video.play();
                if (p && typeof p.catch === 'function') {
                    p.catch(() => {
                        video.muted = true;
                        video.play().catch(() => {});
                    });
                }
            },

            initHls(waitAttempts) {
                this.destroyHls();
                if (!this.mediaEnabled || this.effectiveMediaType !== 'iptv' || !this.mediaUrl) {
                    this.iptvStatus = 'idle';
                    this.iptvError = false;
                    return;
                }
                this.networkErrors = 0;
                this.iptvStatus = 'loading';
                this.iptvError = false;

                this.$nextTick(() => {
                    const video = this.$refs.hlsVideo;
                    if (!video) return;
                    const Hls = window.Hls;
                    if (Hls && Hls.isSupported()) {
                        const hls = new Hls({
                            enableWorker: true,
                            lowLatencyMode: false,
                            maxBufferLength: 20,
                            manifestLoadingMaxRetry: 2,
                            levelLoadingMaxRetry: 2,
                        });
                        this.hlsInstance = hls;
                        hls.loadSource(this.mediaUrl);
                        hls.attachMedia(video);
                        hls.on(Hls.Events.MANIFEST_PARSED, () => {
                            this.networkErrors = 0;
                            this.iptvStatus = 'playing';
                            this.iptvError = false;
                            this.tryPlayVideo(video);
                        });
                        hls.on(Hls.Events.ERROR, (event, data) => {
                            if (!data || !data.fatal) return;
                            if (data.type === Hls.ErrorTypes.NETWORK_ERROR && this.networkErrors < 2) {
                                this.networkErrors += 1;
                                hls.startLoad();
                            } else if (data.type === Hls.ErrorTypes.MEDIA_ERROR) {
                                hls.recoverMediaError();
                            } else {
                                this.destroyHls();
                                this.iptvStatus = 'error';
                                this.iptvError = true;
                                this.scheduleIptvRetry();
                            }
                        });
                    } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
                        video.src = this.mediaUrl;
                        video.onloadedmetadata = () => {
                            this.iptvStatus = 'playing';
                            this.iptvError = false;
                            this.tryPlayVideo(video);
                        };
                        video.onerror = () => {
                            this.iptvStatus = 'error';
                            this.iptvError = true;
                            this.scheduleIptvRetry();
                        };
                    } else if (waitAttempts < 12) {
                        this.hlsWaitTimer = setTimeout(() => this.initHls(waitAttempts + 1), 300);
                    } else {
                        this.iptvStatus = 'error';
                        this.iptvError = true;
                    }
                });
            },

            startDemoMode() {
                this.connectionStatus = 'demo';
                const fireNext = () => {
                    const tpl = DEMO_TICKETS[this.demoIndex % DEMO_TICKETS.length];
                    const next = Object.assign({}, tpl, { id: Date.now() + this.demoIndex });
                    this.demoIndex += 1;
                    if (this.featured) {
                        this.history = this.prependToHistory(this.featured, this.history);
                    }
                    this.featured = next;
                    this.enqueueCall(next);
                };
                fireNext();
                this.demoTimer = setInterval(fireNext, 7000);
            },
        },

        mounted() {
            const ds = this.$el.dataset;
            this.baseUrl = ds.baseUrl || '';
            this.publicId = ds.publicId || '';
            this.unidadeId = ds.unidadeId || '';
            this.mercureUrl = ds.mercureUrl || '';
            this.defaultLogo = ds.defaultLogo || '';
            this.soundBase = ds.soundBase || '/sound/alert';
            this.demoMode = ds.demo === '1';

            this.updateClock();
            setInterval(() => this.updateClock(), 1000);
            this.startMediaTimer();
            if (this.mediaEnabled && this.effectiveMediaType === 'iptv' && this.mediaUrl) {
                this.initHls(0);
            }

            if (this.demoMode) {
                this.startDemoMode();
            } else {
                this.connectSSE();
                this.fetchData();
            }
        },

        beforeDestroy() {
            this.disconnectSSE();
            this.destroyHls();
            if (this.mediaTimerId) clearInterval(this.mediaTimerId);
            if (this.demoTimer) clearInterval(this.demoTimer);
            if (this.animationTimer) clearTimeout(this.animationTimer);
        },
    });
}());
