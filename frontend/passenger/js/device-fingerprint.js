/**
 * Device Fingerprinting SDK for TPT Transport
 * Advanced device identification and account sharing prevention
 */
class DeviceFingerprinting {
    constructor(options = {}) {
        this.options = {
            enableCanvasFingerprint: true,
            enableAudioFingerprint: true,
            enableWebGLFingerprint: true,
            enableFontFingerprint: true,
            enablePluginFingerprint: true,
            enableBehavioralTracking: true,
            apiEndpoint: '/api/device',
            ...options
        };

        this.fingerprint = null;
        this.deviceData = {};
        this.behavioralData = {
            sessionStartTime: Date.now(),
            clickPatterns: [],
            scrollPatterns: [],
            timing: {}
        };

        this.init();
    }

    /**
     * Initialize the fingerprinting system
     */
    async init() {
        try {
            // Start behavioral tracking
            if (this.options.enableBehavioralTracking) {
                this.startBehavioralTracking();
            }

            // Collect device information
            await this.collectDeviceData();

            // Generate fingerprint
            this.fingerprint = await this.generateFingerprint();

            console.log('Device fingerprinting initialized:', {
                fingerprint: this.fingerprint.substring(0, 16) + '...',
                confidence: this.deviceData.confidence || 'unknown'
            });

        } catch (error) {
            console.error('Device fingerprinting initialization failed:', error);
        }
    }

    /**
     * Collect comprehensive device data
     */
    async collectDeviceData() {
        this.deviceData = {
            // Browser and OS information
            user_agent: navigator.userAgent,
            platform: navigator.platform,
            language: navigator.language,
            languages: navigator.languages,

            // Screen and viewport
            screen: {
                width: screen.width,
                height: screen.height,
                colorDepth: screen.colorDepth,
                pixelRatio: window.devicePixelRatio || 1
            },

            // Timezone and locale
            timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            timezoneOffset: new Date().getTimezoneOffset(),

            // Hardware information
            hardwareConcurrency: navigator.hardwareConcurrency,
            deviceMemory: navigator.deviceMemory,
            maxTouchPoints: navigator.maxTouchPoints,
            touchSupport: 'ontouchstart' in window,

            // Network information
            connection: this.getConnectionInfo(),

            // Battery information
            battery: await this.getBatteryInfo(),

            // Cookies and storage
            cookiesEnabled: navigator.cookieEnabled,
            doNotTrack: navigator.doNotTrack,

            // Plugins
            plugins: this.getPluginsInfo(),

            // Fonts
            fonts: await this.getFontsInfo(),

            // Canvas fingerprint
            canvas: this.options.enableCanvasFingerprint ? this.getCanvasFingerprint() : null,

            // WebGL fingerprint
            webgl: this.options.enableWebGLFingerprint ? this.getWebGLFingerprint() : null,

            // Audio fingerprint
            audio: this.options.enableAudioFingerprint ? await this.getAudioFingerprint() : null,

            // Behavioral data
            behavioral: this.behavioralData,

            // Session information
            sessionId: this.getSessionId(),
            referrer: document.referrer,
            timestamp: Date.now()
        };

        return this.deviceData;
    }

    /**
     * Get network connection information
     */
    getConnectionInfo() {
        const connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        if (!connection) return null;

        return {
            effectiveType: connection.effectiveType,
            downlink: connection.downlink,
            rtt: connection.rtt,
            saveData: connection.saveData
        };
    }

    /**
     * Get battery information
     */
    async getBatteryInfo() {
        if (!navigator.getBattery) return null;

        try {
            const battery = await navigator.getBattery();
            return {
                charging: battery.charging,
                level: battery.level,
                chargingTime: battery.chargingTime,
                dischargingTime: battery.dischargingTime
            };
        } catch (error) {
            return null;
        }
    }

    /**
     * Get plugins information
     */
    getPluginsInfo() {
        if (!navigator.plugins) return [];

        const plugins = [];
        for (let i = 0; i < navigator.plugins.length; i++) {
            const plugin = navigator.plugins[i];
            plugins.push({
                name: plugin.name,
                description: plugin.description,
                filename: plugin.filename,
                mimeTypes: Array.from(plugin).map(mt => mt.type)
            });
        }
        return plugins;
    }

    /**
     * Get installed fonts information
     */
    async getFontsInfo() {
        if (!this.options.enableFontFingerprint) return [];

        const fontList = [
            'Arial', 'Arial Black', 'Arial Narrow', 'Arial Rounded MT Bold',
            'Bookman Old Style', 'Bradley Hand', 'Calibri', 'Cambria',
            'Candara', 'Century', 'Century Gothic', 'Century Schoolbook',
            'Comic Sans MS', 'Consolas', 'Courier', 'Courier New',
            'Garamond', 'Georgia', 'Helvetica', 'Impact', 'Lucida Bright',
            'Lucida Calligraphy', 'Lucida Console', 'Lucida Fax',
            'Lucida Handwriting', 'Lucida Sans', 'Lucida Sans Typewriter',
            'Lucida Sans Unicode', 'Microsoft Sans Serif', 'Monaco',
            'Monotype Corsiva', 'MS Gothic', 'MS Outlook', 'MS PGothic',
            'MS Reference Sans Serif', 'MS Sans Serif', 'MS Serif',
            'Palatino Linotype', 'Segoe Print', 'Segoe Script', 'Segoe UI',
            'Segoe UI Light', 'Segoe UI Semibold', 'Segoe UI Symbol',
            'Tahoma', 'Times', 'Times New Roman', 'Trebuchet MS',
            'Verdana', 'Wingdings', 'Wingdings 2', 'Wingdings 3'
        ];

        const availableFonts = [];

        // Use canvas-based font detection
        const canvas = document.createElement('canvas');
        const ctx = canvas.getContext('2d');
        ctx.font = '72px monospace';
        const baselineWidth = ctx.measureText('mmmmmmmmmmlli').width;
        const baselineHeight = ctx.measureText('mmmmmmmmmmlli').actualBoundingBoxAscent || 50;

        for (const font of fontList) {
            ctx.font = `72px "${font}", monospace`;
            const width = ctx.measureText('mmmmmmmmmmlli').width;
            const height = ctx.measureText('mmmmmmmmmmlli').actualBoundingBoxAscent || 50;

            if (width !== baselineWidth || height !== baselineHeight) {
                availableFonts.push(font);
            }
        }

        return availableFonts;
    }

    /**
     * Generate canvas fingerprint
     */
    getCanvasFingerprint() {
        try {
            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');

            // Set canvas size
            canvas.width = 200;
            canvas.height = 50;

            // Draw various shapes and text
            ctx.fillStyle = 'rgb(255, 0, 255)';
            ctx.fillRect(0, 0, 50, 50);

            ctx.fillStyle = 'rgb(0, 255, 255)';
            ctx.fillRect(50, 0, 50, 50);

            ctx.fillStyle = 'rgb(255, 255, 0)';
            ctx.fillRect(100, 0, 50, 50);

            ctx.fillStyle = 'rgb(0, 0, 0)';
            ctx.font = '16px Arial';
            ctx.fillText('Device Fingerprint', 10, 30);

            // Add some geometric shapes
            ctx.beginPath();
            ctx.arc(150, 25, 15, 0, 2 * Math.PI);
            ctx.fill();

            return canvas.toDataURL();
        } catch (error) {
            return null;
        }
    }

    /**
     * Generate WebGL fingerprint
     */
    getWebGLFingerprint() {
        try {
            const canvas = document.createElement('canvas');
            const gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');

            if (!gl) return null;

            const debugInfo = gl.getExtension('WEBGL_debug_renderer_info');
            const renderer = debugInfo ? gl.getParameter(debugInfo.UNMASKED_RENDERER_WEBGL) : null;
            const vendor = debugInfo ? gl.getParameter(debugInfo.UNMASKED_VENDOR_WEBGL) : null;
            const version = gl.getParameter(gl.VERSION);
            const shadingLanguageVersion = gl.getParameter(gl.SHADING_LANGUAGE_VERSION);

            // Get supported extensions
            const extensions = gl.getSupportedExtensions() || [];

            return {
                vendor: vendor,
                renderer: renderer,
                version: version,
                shadingLanguageVersion: shadingLanguageVersion,
                extensions: extensions.slice(0, 10) // First 10 extensions
            };
        } catch (error) {
            return null;
        }
    }

    /**
     * Generate audio fingerprint
     */
    async getAudioFingerprint() {
        try {
            const audioContext = new (window.AudioContext || window.webkitAudioContext)();
            const oscillator = audioContext.createOscillator();
            const analyser = audioContext.createAnalyser();
            const dataArray = new Uint8Array(analyser.frequencyBinCount);

            oscillator.connect(analyser);
            analyser.connect(audioContext.destination);

            oscillator.frequency.setValueAtTime(10000, audioContext.currentTime);
            oscillator.start();
            oscillator.stop(audioContext.currentTime + 0.1);

            return new Promise((resolve) => {
                setTimeout(() => {
                    analyser.getByteFrequencyData(dataArray);
                    audioContext.close();

                    resolve({
                        sampleRate: audioContext.sampleRate,
                        channels: audioContext.destination.channelCount,
                        fingerprint: Array.from(dataArray.slice(0, 50)) // First 50 frequency bins
                    });
                }, 100);
            });
        } catch (error) {
            return null;
        }
    }

    /**
     * Start behavioral tracking
     */
    startBehavioralTracking() {
        // Track clicks
        document.addEventListener('click', (event) => {
            this.behavioralData.clickPatterns.push({
                x: event.clientX,
                y: event.clientY,
                timestamp: Date.now(),
                target: event.target.tagName
            });

            // Keep only last 100 clicks
            if (this.behavioralData.clickPatterns.length > 100) {
                this.behavioralData.clickPatterns.shift();
            }
        });

        // Track scrolling
        let scrollTimeout;
        document.addEventListener('scroll', () => {
            clearTimeout(scrollTimeout);
            scrollTimeout = setTimeout(() => {
                this.behavioralData.scrollPatterns.push({
                    scrollY: window.scrollY,
                    scrollX: window.scrollX,
                    timestamp: Date.now()
                });

                // Keep only last 50 scroll events
                if (this.behavioralData.scrollPatterns.length > 50) {
                    this.behavioralData.scrollPatterns.shift();
                }
            }, 100);
        });

        // Track timing patterns
        this.behavioralData.timing = {
            domContentLoaded: performance.timing.domContentLoadedEventEnd - performance.timing.navigationStart,
            loadComplete: performance.timing.loadEventEnd - performance.timing.navigationStart,
            firstPaint: performance.getEntriesByType('paint')[0]?.startTime || 0,
            firstContentfulPaint: performance.getEntriesByType('paint')[1]?.startTime || 0
        };
    }

    /**
     * Generate device fingerprint hash
     */
    async generateFingerprint() {
        const fingerprintString = JSON.stringify(this.deviceData, Object.keys(this.deviceData).sort());
        const encoder = new TextEncoder();
        const data = encoder.encode(fingerprintString);
        const hashBuffer = await crypto.subtle.digest('SHA-256', data);
        const hashArray = Array.from(new Uint8Array(hashBuffer));
        return hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
    }

    /**
     * Get session ID
     */
    getSessionId() {
        let sessionId = sessionStorage.getItem('tpt_session_id');
        if (!sessionId) {
            sessionId = this.generateUUID();
            sessionStorage.setItem('tpt_session_id', sessionId);
        }
        return sessionId;
    }

    /**
     * Generate UUID
     */
    generateUUID() {
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
            const r = Math.random() * 16 | 0;
            const v = c === 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    /**
     * Send fingerprint to server
     */
    async sendFingerprint() {
        try {
            const response = await fetch(`${this.options.apiEndpoint}/fingerprint`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': `Bearer ${this.getAuthToken()}`
                },
                body: JSON.stringify(this.deviceData)
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }

            const result = await response.json();
            console.log('Fingerprint sent successfully:', result);
            return result;

        } catch (error) {
            console.error('Failed to send fingerprint:', error);
            throw error;
        }
    }

    /**
     * Analyze device for sharing patterns
     */
    async analyzeDevice() {
        try {
            const response = await fetch(`${this.options.apiEndpoint}/analyze`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': `Bearer ${this.getAuthToken()}`
                },
                body: JSON.stringify({
                    device_fingerprint: this.fingerprint,
                    session_id: this.getSessionId()
                })
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }

            const result = await response.json();
            console.log('Device analysis result:', result);
            return result;

        } catch (error) {
            console.error('Failed to analyze device:', error);
            throw error;
        }
    }

    /**
     * Get user's devices
     */
    async getUserDevices() {
        try {
            const response = await fetch(`${this.options.apiEndpoint}/list`, {
                method: 'GET',
                headers: {
                    'Authorization': `Bearer ${this.getAuthToken()}`
                }
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }

            const result = await response.json();
            return result;

        } catch (error) {
            console.error('Failed to get user devices:', error);
            throw error;
        }
    }

    /**
     * Trust a device
     */
    async trustDevice(deviceFingerprint) {
        try {
            const response = await fetch(`${this.options.apiEndpoint}/trust`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': `Bearer ${this.getAuthToken()}`
                },
                body: JSON.stringify({
                    device_fingerprint: deviceFingerprint
                })
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }

            const result = await response.json();
            return result;

        } catch (error) {
            console.error('Failed to trust device:', error);
            throw error;
        }
    }

    /**
     * Block a device
     */
    async blockDevice(deviceFingerprint, reason) {
        try {
            const response = await fetch(`${this.options.apiEndpoint}/block`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': `Bearer ${this.getAuthToken()}`
                },
                body: JSON.stringify({
                    device_fingerprint: deviceFingerprint,
                    reason: reason
                })
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }

            const result = await response.json();
            return result;

        } catch (error) {
            console.error('Failed to block device:', error);
            throw error;
        }
    }

    /**
     * Report suspicious activity
     */
    async reportSuspiciousActivity(activityType, description, severity = 'medium') {
        try {
            const response = await fetch(`${this.options.apiEndpoint}/report`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': `Bearer ${this.getAuthToken()}`
                },
                body: JSON.stringify({
                    device_fingerprint: this.fingerprint,
                    activity_type: activityType,
                    description: description,
                    severity: severity
                })
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}: ${response.statusText}`);
            }

            const result = await response.json();
            return result;

        } catch (error) {
            console.error('Failed to report suspicious activity:', error);
            throw error;
        }
    }

    /**
     * Get authentication token
     */
    getAuthToken() {
        // Try different storage methods
        return localStorage.getItem('auth_token') ||
               sessionStorage.getItem('auth_token') ||
               this.getCookie('auth_token');
    }

    /**
     * Get cookie value
     */
    getCookie(name) {
        const value = `; ${document.cookie}`;
        const parts = value.split(`; ${name}=`);
        if (parts.length === 2) return parts.pop().split(';').shift();
        return null;
    }

    /**
     * Update behavioral data
     */
    updateBehavioralData(data) {
        Object.assign(this.behavioralData, data);
    }

    /**
     * Get current fingerprint
     */
    getFingerprint() {
        return this.fingerprint;
    }

    /**
     * Get device data
     */
    getDeviceData() {
        return this.deviceData;
    }

    /**
     * Check if fingerprinting is supported
     */
    static isSupported() {
        return !!(window.crypto && window.crypto.subtle && window.TextEncoder);
    }

    /**
     * Get browser support information
     */
    static getBrowserSupport() {
        return {
            crypto: !!(window.crypto && window.crypto.subtle),
            textEncoder: !!window.TextEncoder,
            canvas: !!document.createElement('canvas').getContext,
            webgl: !!document.createElement('canvas').getContext('webgl'),
            audio: !!(window.AudioContext || window.webkitAudioContext),
            battery: !!navigator.getBattery,
            connection: !!(navigator.connection || navigator.mozConnection || navigator.webkitConnection)
        };
    }
}

// Export for different module systems
if (typeof module !== 'undefined' && module.exports) {
    module.exports = DeviceFingerprinting;
} else if (typeof define === 'function' && define.amd) {
    define([], function() { return DeviceFingerprinting; });
} else if (typeof window !== 'undefined') {
    window.DeviceFingerprinting = DeviceFingerprinting;
}
