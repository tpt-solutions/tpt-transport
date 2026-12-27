/**
 * TPT Transport Passenger App
 * Main application logic and user interface management
 */

class TPTApp {
    constructor() {
        this.currentUser = null;
        this.currentTrip = null;
        this.webSocket = null;
        this.isOnline = navigator.onLine;
        this.deferredPrompt = null;

        // Localization
        this.currentLanguage = 'en';
        this.translations = {};

        // Dark Mode
        this.isDarkMode = false;

        // Watch App
        this.watchApp = null;
        this.watchConnectivity = null;

        // Initialize app
        this.init();
    }

    /**
     * Initialize the application
     */
    async init() {
        try {
            // Show loading screen
            this.showLoading();

            // Initialize performance optimizations
            await this.initializePerformanceOptimizations();

            // Setup localization
            await this.setupLocalization();

            // Setup dark mode
            this.setupDarkMode();

            // Setup watch app
            this.setupWatchApp();

            // Check if user is authenticated
            if (apiClient.isAuthenticated()) {
                await this.loadUserData();
                this.showApp();
            } else {
                this.showLogin();
            }

            // Setup event listeners
            this.setupEventListeners();

            // Setup service worker
            this.setupServiceWorker();

            // Setup notifications
            this.setupNotifications();

            // Setup network monitoring
            this.setupNetworkMonitoring();

            // Setup PWA install prompt
            this.setupInstallPrompt();

            // Initialize accessibility features
            this.initializeAccessibility();

            // Report performance metrics
            this.reportPerformanceMetrics();

            // Hide loading screen
            this.hideLoading();

        } catch (error) {
            console.error('App initialization failed:', error);
            this.showError('Failed to initialize app. Please refresh the page.');
        }
    }

    /**
     * Setup watch app integration
     */
    setupWatchApp() {
        try {
            // Check if watch app is available
            if (window.WatchApp && this.isWatchOS()) {
                this.watchApp = new window.WatchApp();
                this.setupWatchConnectivity();
                console.log('Watch app initialized');
            } else if (this.isWatchOSEnvironment()) {
                // Load watch app script if in watch environment
                this.loadWatchAppScript();
            }

            // Setup Wear OS app integration
            this.setupWearOSApp();
        } catch (error) {
            console.error('Failed to setup watch app:', error);
        }
    }

    /**
     * Check if running on watchOS
     */
    isWatchOS() {
        return navigator.userAgent.includes('Watch') ||
               window.navigator.standalone === true ||
               /Apple Watch/i.test(navigator.userAgent);
    }

    /**
     * Check if in watch environment
     */
    isWatchOSEnvironment() {
        return window.location.search.includes('watch=true') ||
               window.location.hash.includes('#watch');
    }

    /**
     * Load watch app script
     */
    loadWatchAppScript() {
        const script = document.createElement('script');
        script.src = 'js/watch-app.js';
        script.onload = () => {
            if (window.WatchApp) {
                this.watchApp = new window.WatchApp();
                this.setupWatchConnectivity();
            }
        };
        document.head.appendChild(script);
    }

    /**
     * Setup watch connectivity
     */
    setupWatchConnectivity() {
        if (!window.WatchConnectivity) return;

        this.watchConnectivity = new window.WatchConnectivity.Session();

        // Handle messages from watch
        this.watchConnectivity.onReceiveMessage = (message) => {
            this.handleWatchMessage(message);
        };

        // Handle connectivity changes
        this.watchConnectivity.onReachabilityChanged = (reachable) => {
            console.log('Watch connectivity changed:', reachable);
            if (reachable) {
                this.syncDataToWatch();
            }
        };

        this.watchConnectivity.activate();
    }

    /**
     * Setup Wear OS app integration
     */
    setupWearOSApp() {
        try {
            // Check if Wear OS app is available
            if (window.WearOSApp && this.isWearOSDevice()) {
                this.wearOSApp = new window.WearOSApp();
                this.setupWearOSConnectivity();
                console.log('Wear OS app initialized');
            } else if (this.isWearOSEnvironment()) {
                // Load Wear OS app script if in Wear OS environment
                this.loadWearOSAppScript();
            }
        } catch (error) {
            console.error('Failed to setup Wear OS app:', error);
        }
    }

    /**
     * Check if running on Wear OS device
     */
    isWearOSDevice() {
        return navigator.userAgent.includes('Android') &&
               (window.devicePixelRatio > 2 || window.innerWidth < 400) &&
               /Wear|Android Wear/i.test(navigator.userAgent);
    }

    /**
     * Check if in Wear OS environment
     */
    isWearOSEnvironment() {
        return window.location.search.includes('wear=true') ||
               window.location.hash.includes('#wear');
    }

    /**
     * Load Wear OS app script
     */
    loadWearOSAppScript() {
        const script = document.createElement('script');
        script.src = 'js/wear-os-app.js';
        script.onload = () => {
            if (window.WearOSApp) {
                this.wearOSApp = new window.WearOSApp();
                this.setupWearOSConnectivity();
            }
        };
        document.head.appendChild(script);
    }

    /**
     * Setup Wear OS connectivity
     */
    setupWearOSConnectivity() {
        if (!window.WearableAPI) return;

        // Initialize Wearable Data Layer API
        this.wearableDataClient = new window.WearableAPI.DataClient();
        this.wearableMessageClient = new window.WearableAPI.MessageClient();

        // Handle data changes from Wear OS
        this.wearableDataClient.onDataChanged = (data) => {
            this.handleWearOSData(data);
        };

        // Handle messages from Wear OS
        this.wearableMessageClient.onMessageReceived = (message) => {
            this.handleWearOSMessage(message);
        };

        // Handle connectivity changes
        this.wearableMessageClient.onCapabilityChanged = (capability) => {
            console.log('Wear OS connectivity changed:', capability);
            if (capability.nodes.length > 0) {
                this.syncDataToWearOS();
            }
        };

        console.log('Wear OS connectivity initialized');
    }

    /**
     * Handle data changes from Wear OS
     */
    handleWearOSData(data) {
        switch (data.type) {
            case 'trip-update':
                this.handleTripUpdate(data.payload);
                break;
            case 'balance-update':
                this.updateBalance(data.payload);
                break;
            case 'user-sync':
                this.syncUserData(data.payload);
                break;
        }
    }

    /**
     * Handle messages from Wear OS
     */
    handleWearOSMessage(message) {
        switch (message.type) {
            case 'start-trip':
                this.startTrip();
                break;
            case 'end-trip':
                this.endTrip();
                break;
            case 'request-qr':
                this.sendQRCodeToWearOS();
                break;
            case 'request-update':
                this.syncDataToWearOS();
                break;
            case 'wear-terminated':
                console.log('Wear OS app terminated');
                break;
        }
    }

    /**
     * Send QR code to Wear OS
     */
    async sendQRCodeToWearOS() {
        try {
            const qrCode = await apiClient.generateQRCode();
            this.sendMessageToWearOS({
                type: 'qr-code',
                data: { code: qrCode }
            });
        } catch (error) {
            console.error('Failed to send QR code to Wear OS:', error);
        }
    }

    /**
     * Sync data to Wear OS
     */
    syncDataToWearOS() {
        if (!this.wearableDataClient) return;

        const syncData = {
            user: this.currentUser ? {
                name: `${this.currentUser.first_name} ${this.currentUser.last_name}`,
                balance: this.currentUser.balance
            } : null,
            currentTrip: this.currentTrip,
            timestamp: new Date().toISOString()
        };

        this.wearableDataClient.putDataItem('/sync', syncData);
    }

    /**
     * Send message to Wear OS
     */
    sendMessageToWearOS(message) {
        if (this.wearableMessageClient) {
            this.wearableMessageClient.sendMessage(message);
        }
    }

    /**
     * Handle messages from watch
     */
    handleWatchMessage(message) {
        switch (message.type) {
            case 'start-trip':
                this.startTrip();
                break;
            case 'end-trip':
                this.endTrip();
                break;
            case 'request-qr':
                this.sendQRCodeToWatch();
                break;
            case 'request-update':
                this.syncDataToWatch();
                break;
            case 'watch-terminated':
                console.log('Watch app terminated');
                break;
        }
    }

    /**
     * Send QR code to watch
     */
    async sendQRCodeToWatch() {
        try {
            const qrCode = await apiClient.generateQRCode();
            this.sendMessageToWatch({
                type: 'qr-code',
                data: { code: qrCode }
            });
        } catch (error) {
            console.error('Failed to send QR code to watch:', error);
        }
    }

    /**
     * Sync data to watch
     */
    syncDataToWatch() {
        if (!this.watchConnectivity || !this.watchConnectivity.isReachable) return;

        const syncData = {
            user: this.currentUser ? {
                name: `${this.currentUser.first_name} ${this.currentUser.last_name}`,
                balance: this.currentUser.balance
            } : null,
            currentTrip: this.currentTrip,
            timestamp: new Date().toISOString()
        };

        this.sendMessageToWatch({
            type: 'sync-data',
            data: syncData
        });
    }

    /**
     * Send message to watch
     */
    sendMessageToWatch(message) {
        if (this.watchConnectivity && this.watchConnectivity.isReachable) {
            this.watchConnectivity.sendMessage(message);
        }
    }

    /**
     * Setup localization
     */
    async setupLocalization() {
        try {
            // Detect browser language or get from localStorage
            this.currentLanguage = localStorage.getItem('tpt_language') ||
                                 navigator.language.split('-')[0] ||
                                 'en';

            // Load translations for current language
            await this.loadTranslations(this.currentLanguage);

            // Apply translations to UI
            this.applyTranslations();

            // Setup language switcher
            this.setupLanguageSwitcher();

            console.log(`Localization initialized with language: ${this.currentLanguage}`);
        } catch (error) {
            console.error('Failed to setup localization:', error);
            // Fallback to English
            this.currentLanguage = 'en';
            this.translations = {};
        }
    }

    /**
     * Load translations for a specific language
     */
    async loadTranslations(language) {
        try {
            const response = await fetch(`/locales/${language}.json`);
            if (!response.ok) {
                throw new Error(`Failed to load translations for ${language}`);
            }
            this.translations = await response.json();
        } catch (error) {
            console.warn(`Failed to load translations for ${language}, using English fallback:`, error);
            // Load English as fallback
            if (language !== 'en') {
                await this.loadTranslations('en');
            } else {
                this.translations = {};
            }
        }
    }

    /**
     * Apply translations to all UI elements
     */
    applyTranslations() {
        // Update document title
        if (this.translations.app?.title) {
            document.title = this.translations.app.title;
        }

        // Update all elements with data-i18n attribute
        document.querySelectorAll('[data-i18n]').forEach(element => {
            const key = element.getAttribute('data-i18n');
            const translation = this.getTranslation(key);

            if (translation) {
                if (element.tagName === 'INPUT' && element.hasAttribute('placeholder')) {
                    element.placeholder = translation;
                } else if (element.tagName === 'IMG' && element.hasAttribute('alt')) {
                    element.alt = translation;
                } else {
                    element.textContent = translation;
                }
            }
        });

        // Update aria-labels
        document.querySelectorAll('[data-i18n-aria]').forEach(element => {
            const key = element.getAttribute('data-i18n-aria');
            const translation = this.getTranslation(key);
            if (translation) {
                element.setAttribute('aria-label', translation);
            }
        });

        // Update form labels
        document.querySelectorAll('label[data-i18n]').forEach(label => {
            const key = label.getAttribute('data-i18n');
            const translation = this.getTranslation(key);
            if (translation) {
                label.textContent = translation;
            }
        });

        // Update select options
        document.querySelectorAll('option[data-i18n]').forEach(option => {
            const key = option.getAttribute('data-i18n');
            const translation = this.getTranslation(key);
            if (translation) {
                option.textContent = translation;
            }
        });

        // Update button values
        document.querySelectorAll('input[type="submit"], input[type="button"], button').forEach(button => {
            const key = button.getAttribute('data-i18n');
            if (key) {
                const translation = this.getTranslation(key);
                if (translation) {
                    if (button.tagName === 'INPUT') {
                        button.value = translation;
                    } else {
                        button.textContent = translation;
                    }
                }
            }
        });

        // Update meta descriptions
        const metaDescription = document.querySelector('meta[name="description"]');
        if (metaDescription && this.translations.app?.description) {
            metaDescription.setAttribute('content', this.translations.app.description);
        }

        // Announce language change to screen readers
        this.announceToScreenReader(`Language changed to ${this.getCurrentLanguageName()}`, 'polite');
    }

    /**
     * Get translation for a key
     */
    getTranslation(key) {
        if (!key || !this.translations) return key;

        const keys = key.split('.');
        let value = this.translations;

        for (const k of keys) {
            if (value && typeof value === 'object' && k in value) {
                value = value[k];
            } else {
                return key; // Return key if translation not found
            }
        }

        return typeof value === 'string' ? value : key;
    }

    /**
     * Get current language name
     */
    getCurrentLanguageName() {
        const languageNames = {
            'en': 'English',
            'es': 'Español',
            'fr': 'Français',
            'de': 'Deutsch',
            'it': 'Italiano',
            'pt': 'Português',
            'zh': '中文',
            'ja': '日本語',
            'ko': '한국어',
            'ar': 'العربية',
            'hi': 'हिन्दी',
            'bn': 'বাংলা',
            'ur': 'اردو',
            'tr': 'Türkçe',
            'ta': 'தமிழ்',
            'te': 'తెలుగు',
            'mr': 'मराठी',
            'vi': 'Tiếng Việt',
            'th': 'ไทย',
            'fa': 'فارسی',
            'ms': 'Bahasa Melayu'
        };
        return languageNames[this.currentLanguage] || this.currentLanguage;
    }

    /**
     * Switch to a different language
     */
    async switchLanguage(language) {
        if (language === this.currentLanguage) return;

        try {
            // Load new translations
            await this.loadTranslations(language);

            // Update current language
            this.currentLanguage = language;

            // Save to localStorage
            localStorage.setItem('tpt_language', language);

            // Apply translations
            this.applyTranslations();

            // Update language selector
            this.updateLanguageSelector();

            // Refresh any dynamic content
            await this.refreshLocalizedContent();

            console.log(`Switched to language: ${language}`);

        } catch (error) {
            console.error('Failed to switch language:', error);
            this.showNotification('Failed to switch language. Please try again.', 'error');
        }
    }

    /**
     * Setup language switcher
     */
    setupLanguageSwitcher() {
        const languageSelector = document.getElementById('language-selector');
        if (!languageSelector) return;

        // Populate language options
        const languages = [
            { code: 'en', name: 'English' },
            { code: 'es', name: 'Español' },
            { code: 'fr', name: 'Français' },
            { code: 'de', name: 'Deutsch' },
            { code: 'it', name: 'Italiano' },
            { code: 'pt', name: 'Português' },
            { code: 'zh', name: '中文' },
            { code: 'ja', name: '日本語' },
            { code: 'ko', name: '한국어' },
            { code: 'ar', name: 'العربية' },
            { code: 'hi', name: 'हिन्दी' },
            { code: 'bn', name: 'বাংলা' },
            { code: 'ur', name: 'اردو' },
            { code: 'tr', name: 'Türkçe' },
            { code: 'ta', name: 'தமிழ்' },
            { code: 'te', name: 'తెలుగు' },
            { code: 'mr', name: 'मराठी' },
            { code: 'vi', name: 'Tiếng Việt' },
            { code: 'th', name: 'ไทย' },
            { code: 'fa', name: 'فارسی' },
            { code: 'ms', name: 'Bahasa Melayu' }
        ];

        languageSelector.innerHTML = languages.map(lang => `
            <option value="${lang.code}" ${lang.code === this.currentLanguage ? 'selected' : ''}>
                ${lang.name}
            </option>
        `).join('');

        // Add change event listener
        languageSelector.addEventListener('change', (e) => {
            this.switchLanguage(e.target.value);
        });

        // Set initial value
        languageSelector.value = this.currentLanguage;
    }

    /**
     * Update language selector display
     */
    updateLanguageSelector() {
        const languageSelector = document.getElementById('language-selector');
        if (languageSelector) {
            languageSelector.value = this.currentLanguage;
        }
    }

    /**
     * Refresh content that needs re-localization
     */
    async refreshLocalizedContent() {
        // Refresh trips list with localized dates
        if (document.getElementById('trips-page').classList.contains('active')) {
            await this.loadAllTrips();
        }

        // Refresh support tickets
        if (document.getElementById('support-page').classList.contains('active')) {
            await this.loadSupportPageData();
        }

        // Refresh groups
        if (document.getElementById('groups-page').classList.contains('active')) {
            await this.loadUserGroups();
        }

        // Refresh notifications
        this.updateNotificationBadge();
    }

    /**
     * Setup dark mode
     */
    setupDarkMode() {
        // Check for saved preference or system preference
        const savedPreference = localStorage.getItem('tpt_dark_mode');
        const systemPreference = window.matchMedia('(prefers-color-scheme: dark)').matches;

        // Determine initial state
        if (savedPreference !== null) {
            this.isDarkMode = savedPreference === 'true';
        } else {
            this.isDarkMode = systemPreference;
        }

        // Apply initial theme
        this.applyDarkMode();

        // Listen for system preference changes
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', (e) => {
            // Only auto-switch if no manual preference is saved
            if (localStorage.getItem('tpt_dark_mode') === null) {
                this.isDarkMode = e.matches;
                this.applyDarkMode();
            }
        });

        // Setup dark mode toggle
        this.setupDarkModeToggle();

        console.log(`Dark mode initialized: ${this.isDarkMode ? 'enabled' : 'disabled'}`);
    }

    /**
     * Setup dark mode toggle
     */
    setupDarkModeToggle() {
        const darkModeToggle = document.getElementById('dark-mode-toggle');
        if (!darkModeToggle) return;

        // Set initial state
        darkModeToggle.checked = this.isDarkMode;

        // Add change event listener
        darkModeToggle.addEventListener('change', (e) => {
            this.toggleDarkMode(e.target.checked);
        });
    }

    /**
     * Toggle dark mode
     */
    toggleDarkMode(enabled) {
        this.isDarkMode = enabled;

        // Save preference
        localStorage.setItem('tpt_dark_mode', enabled.toString());

        // Apply theme
        this.applyDarkMode();

        // Announce to screen readers
        this.announceToScreenReader(`Dark mode ${enabled ? 'enabled' : 'disabled'}`, 'polite');

        console.log(`Dark mode ${enabled ? 'enabled' : 'disabled'}`);
    }

    /**
     * Apply dark mode styles
     */
    applyDarkMode() {
        const root = document.documentElement;

        if (this.isDarkMode) {
            // Apply dark mode CSS variables
            root.style.setProperty('--primary-color', 'var(--dark-primary-color)');
            root.style.setProperty('--primary-dark', 'var(--dark-primary-dark)');
            root.style.setProperty('--primary-light', 'var(--dark-primary-light)');
            root.style.setProperty('--secondary-color', 'var(--dark-secondary-color)');
            root.style.setProperty('--secondary-dark', 'var(--dark-secondary-dark)');
            root.style.setProperty('--accent-color', 'var(--dark-accent-color)');
            root.style.setProperty('--error-color', 'var(--dark-error-color)');
            root.style.setProperty('--warning-color', 'var(--dark-warning-color)');
            root.style.setProperty('--success-color', 'var(--dark-success-color)');
            root.style.setProperty('--info-color', 'var(--dark-info-color)');

            root.style.setProperty('--text-primary', 'var(--dark-text-primary)');
            root.style.setProperty('--text-secondary', 'var(--dark-text-secondary)');
            root.style.setProperty('--text-disabled', 'var(--dark-text-disabled)');
            root.style.setProperty('--text-on-primary', 'var(--dark-text-on-primary)');
            root.style.setProperty('--text-on-secondary', 'var(--dark-text-on-secondary)');

            root.style.setProperty('--bg-primary', 'var(--dark-bg-primary)');
            root.style.setProperty('--bg-secondary', 'var(--dark-bg-secondary)');
            root.style.setProperty('--bg-tertiary', 'var(--dark-bg-tertiary)');
            root.style.setProperty('--bg-overlay', 'var(--dark-bg-overlay)');
            root.style.setProperty('--bg-modal', 'var(--dark-bg-modal)');

            root.style.setProperty('--border-light', 'var(--dark-border-light)');
            root.style.setProperty('--border-medium', 'var(--dark-border-medium)');
            root.style.setProperty('--border-dark', 'var(--dark-border-dark)');

            // Add dark mode class to body for additional styling
            document.body.classList.add('dark-mode');
        } else {
            // Reset to light mode (default values)
            root.style.setProperty('--primary-color', '#2196F3');
            root.style.setProperty('--primary-dark', '#1976D2');
            root.style.setProperty('--primary-light', '#BBDEFB');
            root.style.setProperty('--secondary-color', '#FF9800');
            root.style.setProperty('--secondary-dark', '#F57C00');
            root.style.setProperty('--accent-color', '#4CAF50');
            root.style.setProperty('--error-color', '#F44336');
            root.style.setProperty('--warning-color', '#FF9800');
            root.style.setProperty('--success-color', '#4CAF50');
            root.style.setProperty('--info-color', '#2196F3');

            root.style.setProperty('--text-primary', '#212121');
            root.style.setProperty('--text-secondary', '#757575');
            root.style.setProperty('--text-disabled', '#BDBDBD');
            root.style.setProperty('--text-on-primary', '#FFFFFF');
            root.style.setProperty('--text-on-secondary', '#FFFFFF');

            root.style.setProperty('--bg-primary', '#FFFFFF');
            root.style.setProperty('--bg-secondary', '#F5F5F5');
            root.style.setProperty('--bg-tertiary', '#EEEEEE');
            root.style.setProperty('--bg-overlay', 'rgba(0, 0, 0, 0.5)');
            root.style.setProperty('--bg-modal', 'rgba(0, 0, 0, 0.6)');

            root.style.setProperty('--border-light', '#E0E0E0');
            root.style.setProperty('--border-medium', '#BDBDBD');
            root.style.setProperty('--border-dark', '#757575');

            // Remove dark mode class
            document.body.classList.remove('dark-mode');
        }

        // Update meta theme-color for mobile browsers
        const metaThemeColor = document.querySelector('meta[name="theme-color"]');
        if (metaThemeColor) {
            metaThemeColor.setAttribute('content', this.isDarkMode ? '#121212' : '#2196F3');
        }

        // Update manifest theme color if it exists
        const manifestLink = document.querySelector('link[rel="manifest"]');
        if (manifestLink) {
            // Note: In a real implementation, you might want to update the manifest.json file
            // or use different manifest files for light/dark themes
        }
    }

    /**
     * Setup event listeners
     */
    setupEventListeners() {
        // Navigation
        document.getElementById('menu-btn').addEventListener('click', () => this.toggleSidebar());
        document.querySelectorAll('.nav-link').forEach(link => {
            link.addEventListener('click', (e) => this.navigateToPage(e.currentTarget.dataset.page));
            link.addEventListener('keydown', (e) => this.handleNavKeydown(e));
        });

        // Quick actions
        document.getElementById('start-trip-btn').addEventListener('click', () => this.startTrip());
        document.getElementById('scan-qr-btn').addEventListener('click', () => this.showQRScanner());
        document.getElementById('add-funds-btn').addEventListener('click', () => this.showAddFunds());

        // Support actions
        document.getElementById('new-ticket-btn').addEventListener('click', () => this.showNewTicketModal());
        document.getElementById('create-first-ticket-btn').addEventListener('click', () => this.showNewTicketModal());
        document.getElementById('ticket-status-filter').addEventListener('change', () => this.loadSupportTickets());
        document.getElementById('kb-search-btn').addEventListener('click', () => this.searchKnowledgeBase());

        // Trip actions
        document.getElementById('end-trip-btn').addEventListener('click', () => this.endTrip());

        // Group actions
        document.getElementById('create-group-btn').addEventListener('click', () => this.showCreateGroup());

        // Payment actions
        document.getElementById('add-funds-page-btn').addEventListener('click', () => this.showAddFunds());
        document.getElementById('send-gift-btn').addEventListener('click', () => this.showSendGift());

        // Profile actions
        document.getElementById('update-profile-btn').addEventListener('click', () => this.updateProfile());

        // Logout
        document.getElementById('logout-btn').addEventListener('click', () => this.logout());

        // Modal close buttons
        document.querySelectorAll('.modal-close').forEach(btn => {
            btn.addEventListener('click', () => this.closeAllModals());
        });

        // Click outside modal to close
        document.querySelectorAll('.modal').forEach(modal => {
            modal.addEventListener('click', (e) => {
                if (e.target === modal) {
                    this.closeAllModals();
                }
            });
        });

        // Keyboard shortcuts and accessibility
        document.addEventListener('keydown', (e) => this.handleKeyboard(e));

        // Focus management
        document.addEventListener('focusin', (e) => this.handleFocusIn(e));

        // Skip links
        document.querySelectorAll('.skip-link').forEach(link => {
            link.addEventListener('click', (e) => this.handleSkipLink(e));
        });

        // ARIA live regions
        this.setupAriaLiveRegions();
    }

    /**
     * Setup service worker
     */
    setupServiceWorker() {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/sw.js')
                .then(registration => {
                    console.log('Service Worker registered:', registration);

                    // Handle updates
                    registration.addEventListener('updatefound', () => {
                        const newWorker = registration.installing;
                        newWorker.addEventListener('statechange', () => {
                            if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                                this.showUpdatePrompt();
                            }
                        });
                    });
                })
                .catch(error => {
                    console.error('Service Worker registration failed:', error);
                });
        }
    }

    /**
     * Setup network monitoring
     */
    setupNetworkMonitoring() {
        window.addEventListener('online', () => {
            this.isOnline = true;
            this.hideOfflineIndicator();
            this.syncOfflineData();
        });

        window.addEventListener('offline', () => {
            this.isOnline = false;
            this.showOfflineIndicator();
        });
    }

    /**
     * Setup PWA install prompt
     */
    setupInstallPrompt() {
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            this.deferredPrompt = e;
            this.showInstallPrompt();
        });
    }

    /**
     * Setup notifications
     */
    async setupNotifications() {
        try {
            // Initialize notification manager
            await initNotificationManager();

            // Check if notifications are supported
            if (!window.NotificationManager || !window.NotificationManager.isNotificationSupported()) {
                console.warn('Notifications are not supported in this browser');
                return;
            }

            // Request notification permission if not already granted
            const permission = window.NotificationManager.getPermissionStatus();
            if (permission === 'default') {
                // Show permission request after a short delay
                setTimeout(() => {
                    this.showNotificationPermissionPrompt();
                }, 2000);
            } else if (permission === 'granted') {
                console.log('Notification permission already granted');
            }

            // Setup notification badge update
            this.updateNotificationBadge();

        } catch (error) {
            console.error('Failed to setup notifications:', error);
        }
    }

    /**
     * Load user data
     */
    async loadUserData() {
        try {
            // Try to get from localStorage first
            this.currentUser = apiClient.getStoredUser();

            if (!this.currentUser) {
                // Fetch from API
                this.currentUser = await apiClient.getCurrentUser();
                apiClient.setStoredUser(this.currentUser);
            }

            this.updateUserInterface();
            this.connectWebSocket();
            await this.loadInitialData();

        } catch (error) {
            console.error('Failed to load user data:', error);
            apiClient.logout();
        }
    }

    /**
     * Load initial app data
     */
    async loadInitialData() {
        try {
            // Load balance
            const balance = await apiClient.getBalance();
            this.updateBalance(balance);

            // Load recent trips
            await this.loadRecentTrips();

            // Load nearby routes
            await this.loadNearbyRoutes();

            // Check for active trip
            await this.checkActiveTrip();

            // Sync data to watch if available
            this.syncDataToWatch();

        } catch (error) {
            console.error('Failed to load initial data:', error);
        }
    }

    /**
     * Update user interface with current user data
     */
    updateUserInterface() {
        if (!this.currentUser) return;

        // Update sidebar
        const userInitials = this.getUserInitials(this.currentUser);
        document.getElementById('user-avatar').textContent = userInitials;
        document.getElementById('user-name').textContent =
            `${this.currentUser.first_name} ${this.currentUser.last_name}`;

        // Update profile form
        document.getElementById('user-initials').textContent = userInitials;
        document.getElementById('profile-first-name').value = this.currentUser.first_name || '';
        document.getElementById('profile-last-name').value = this.currentUser.last_name || '';
        document.getElementById('profile-email').value = this.currentUser.email || '';
        document.getElementById('profile-phone').value = this.currentUser.phone || '';
    }

    /**
     * Get user initials
     */
    getUserInitials(user) {
        if (!user) return 'U';
        const first = user.first_name?.charAt(0) || '';
        const last = user.last_name?.charAt(0) || '';
        return (first + last).toUpperCase() || 'U';
    }

    /**
     * Update balance display
     */
    updateBalance(balance) {
        const balanceText = `$${balance.amount.toFixed(2)}`;
        document.getElementById('user-balance').textContent = balanceText;
        document.getElementById('account-balance').textContent = balanceText;

        // Update watch if available
        this.sendMessageToWatch({
            type: 'balance-update',
            data: balance
        });
    }

    /**
     * Load recent trips
     */
    async loadRecentTrips() {
        try {
            const trips = await apiClient.getUserTrips({ limit: 5 });

            const tripsList = document.getElementById('recent-trips-list');
            tripsList.innerHTML = '';

            if (trips.length === 0) {
                tripsList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">🚌</span>
                        <p>No recent trips</p>
                        <p>Start your first trip to see it here</p>
                    </div>
                `;
                return;
            }

            trips.forEach(trip => {
                const tripElement = this.createTripElement(trip);
                tripsList.appendChild(tripElement);
            });

        } catch (error) {
            console.error('Failed to load recent trips:', error);
        }
    }

    /**
     * Load nearby routes
     */
    async loadNearbyRoutes() {
        try {
            // Get user location
            const position = await this.getCurrentPosition();
            const routes = await apiClient.getRoutes({
                lat: position.coords.latitude,
                lng: position.coords.longitude,
                radius: 1000 // 1km radius
            });

            const routesList = document.getElementById('nearby-routes-list');
            routesList.innerHTML = '';

            if (routes.length === 0) {
                routesList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">🗺️</span>
                        <p>No routes nearby</p>
                        <p>Try moving to a different location</p>
                    </div>
                `;
                return;
            }

            routes.forEach(route => {
                const routeElement = this.createRouteElement(route);
                routesList.appendChild(routeElement);
            });

        } catch (error) {
            console.error('Failed to load nearby routes:', error);
            document.getElementById('nearby-routes-list').innerHTML = `
                <div class="empty-state">
                    <span class="empty-icon">📍</span>
                    <p>Unable to find nearby routes</p>
                    <p>Please enable location services</p>
                </div>
            `;
        }
    }

    /**
     * Check for active trip
     */
    async checkActiveTrip() {
        try {
            const trips = await apiClient.getUserTrips({ status: 'active' });

            if (trips.length > 0) {
                this.currentTrip = trips[0];
                this.showActiveTrip();
            }
        } catch (error) {
            console.error('Failed to check active trip:', error);
        }
    }

    /**
     * Show active trip
     */
    showActiveTrip() {
        if (!this.currentTrip) return;

        const tripCard = document.getElementById('current-trip-card');
        document.getElementById('current-trip-route').textContent =
            `Route: ${this.currentTrip.route?.name || 'Unknown'}`;
        document.getElementById('current-trip-time').textContent =
            `Started: ${new Date(this.currentTrip.start_time).toLocaleTimeString()}`;
        document.getElementById('current-trip-fare').textContent =
            `$${this.currentTrip.fare_amount?.toFixed(2) || '0.00'}`;

        tripCard.style.display = 'block';

        // Update watch if available
        this.sendMessageToWatch({
            type: 'trip-update',
            data: this.currentTrip
        });
    }

    /**
     * Hide active trip
     */
    hideActiveTrip() {
        document.getElementById('current-trip-card').style.display = 'none';
        this.currentTrip = null;

        // Update watch if available
        this.sendMessageToWatch({
            type: 'trip-update',
            data: null
        });
    }

    /**
     * Create trip element
     */
    createTripElement(trip) {
        const div = document.createElement('div');
        div.className = 'trip-item';

        const statusClass = trip.status === 'completed' ? 'success' :
                           trip.status === 'cancelled' ? 'error' : 'info';

        div.innerHTML = `
            <div class="trip-info">
                <div class="trip-route">${trip.route?.name || 'Unknown Route'}</div>
                <div class="trip-time">${new Date(trip.start_time).toLocaleDateString()}</div>
                <div class="trip-fare">$${trip.fare_amount?.toFixed(2) || '0.00'}</div>
            </div>
            <span class="trip-status ${statusClass}">${trip.status}</span>
        `;

        return div;
    }

    /**
     * Create route element
     */
    createRouteElement(route) {
        const div = document.createElement('div');
        div.className = 'route-item';

        div.innerHTML = `
            <div class="route-info">
                <div class="route-name">${route.name}</div>
                <div class="route-details">${route.start_location} → ${route.end_location}</div>
                <div class="route-distance">${route.distance_km} km</div>
            </div>
            <button class="btn primary" onclick="app.selectRoute('${route.id}')">Select</button>
        `;

        return div;
    }

    /**
     * Navigation
     */
    navigateToPage(pageId) {
        // Update active navigation
        document.querySelectorAll('.nav-item').forEach(item => {
            item.classList.remove('active');
        });
        document.querySelector(`[data-page="${pageId}"]`).classList.add('active');

        // Update active page
        document.querySelectorAll('.page').forEach(page => {
            page.classList.remove('active');
        });
        document.getElementById(`${pageId}-page`).classList.add('active');

        // Close sidebar on mobile
        if (window.innerWidth < 768) {
            this.closeSidebar();
        }

        // Load page-specific data
        this.loadPageData(pageId);
    }

    /**
     * Load page-specific data
     */
    async loadPageData(pageId) {
        switch (pageId) {
            case 'trips':
                await this.loadAllTrips();
                break;
            case 'groups':
                await this.loadUserGroups();
                break;
            case 'payments':
                await this.loadPaymentHistory();
                break;
            case 'support':
                await this.loadSupportPageData();
                break;
        }
    }

    /**
     * Trip Management
     */
    async startTrip() {
        try {
            // Get current location
            const position = await this.getCurrentPosition();

            // Create trip
            const tripData = {
                start_location: {
                    lat: position.coords.latitude,
                    lng: position.coords.longitude
                }
            };

            const trip = await apiClient.createTrip(tripData);
            this.currentTrip = trip;
            this.showActiveTrip();

            this.showNotification('Trip started successfully!', 'success');

        } catch (error) {
            console.error('Failed to start trip:', error);
            this.showNotification('Failed to start trip. Please try again.', 'error');
        }
    }

    async endTrip() {
        if (!this.currentTrip) return;

        try {
            // Get current location
            const position = await this.getCurrentPosition();

            const completionData = {
                end_location: {
                    lat: position.coords.latitude,
                    lng: position.coords.longitude
                },
                checkout_method: 'manual'
            };

            await apiClient.completeTrip(this.currentTrip.id, completionData);
            this.hideActiveTrip();

            this.showNotification('Trip completed successfully!', 'success');
            await this.loadRecentTrips(); // Refresh trips list

        } catch (error) {
            console.error('Failed to end trip:', error);
            this.showNotification('Failed to end trip. Please try again.', 'error');
        }
    }

    /**
     * Geolocation
     */
    getCurrentPosition() {
        return new Promise((resolve, reject) => {
            if (!navigator.geolocation) {
                reject(new Error('Geolocation is not supported'));
                return;
            }

            navigator.geolocation.getCurrentPosition(resolve, reject, {
                enableHighAccuracy: true,
                timeout: 10000,
                maximumAge: 300000 // 5 minutes
            });
        });
    }

    /**
     * WebSocket Connection
     */
    connectWebSocket() {
        this.webSocket = apiClient.connectWebSocket(
            (message) => this.handleWebSocketMessage(message),
            (error) => console.error('WebSocket error:', error),
            (event) => console.log('WebSocket closed:', event)
        );
    }

    handleWebSocketMessage(message) {
        switch (message.type) {
            case 'trip.update':
                this.handleTripUpdate(message.data);
                break;
            case 'payment.notification':
                this.handlePaymentNotification(message.data);
                break;
            case 'location.update':
                // Handle location updates if needed
                break;
        }
    }

    handleTripUpdate(data) {
        if (this.currentTrip && this.currentTrip.id === data.trip_id) {
            if (data.status === 'completed') {
                this.hideActiveTrip();
                this.showNotification('Trip completed!', 'success');
            }
        }

        // Update watch if available
        this.sendMessageToWatch({
            type: 'trip-update',
            data: data
        });
    }

    handlePaymentNotification(data) {
        this.showNotification(`Payment: ${data.type} - $${data.amount}`, 'info');
        // Refresh balance
        apiClient.getBalance().then(balance => this.updateBalance(balance));
    }

    /**
     * UI Utilities
     */
    toggleSidebar() {
        const sidebar = document.getElementById('sidebar');
        const mainContent = document.getElementById('main-content');

        sidebar.classList.toggle('open');
        mainContent.classList.toggle('sidebar-open');
    }

    closeSidebar() {
        const sidebar = document.getElementById('sidebar');
        const mainContent = document.getElementById('main-content');

        sidebar.classList.remove('open');
        mainContent.classList.remove('sidebar-open');
    }

    closeAllModals() {
        document.querySelectorAll('.modal').forEach(modal => {
            modal.classList.remove('show');
        });
    }

    showLoading() {
        document.getElementById('loading-screen').style.display = 'flex';
        document.getElementById('app').style.display = 'none';
    }

    hideLoading() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'block';
    }

    showApp() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'block';
    }

    showLogin() {
        // Would show login/register forms
        console.log('Login screen would be shown here');
    }

    showOfflineIndicator() {
        document.getElementById('offline-indicator').style.display = 'flex';
    }

    hideOfflineIndicator() {
        document.getElementById('offline-indicator').style.display = 'none';
    }

    showUpdatePrompt() {
        document.getElementById('update-prompt').style.display = 'block';
    }

    showInstallPrompt() {
        // Would show PWA install prompt
        console.log('Install prompt would be shown here');
    }

    showNotification(message, type = 'info') {
        // Simple notification - could be enhanced with a proper notification system
        const notification = document.createElement('div');
        notification.className = `notification ${type}`;
        notification.textContent = message;

        document.body.appendChild(notification);

        setTimeout(() => {
            notification.remove();
        }, 3000);
    }

    showError(message) {
        const errorDiv = document.createElement('div');
        errorDiv.className = 'error-message';
        errorDiv.innerHTML = `
            <h3>Error</h3>
            <p>${message}</p>
            <button onclick="location.reload()">Refresh Page</button>
        `;

        document.body.appendChild(errorDiv);
    }

    /**
     * Keyboard shortcuts
     */
    handleKeyboard(e) {
        // Escape key closes modals
        if (e.key === 'Escape') {
            this.closeAllModals();
        }

        // Ctrl/Cmd + K opens search (future feature)
        if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
            e.preventDefault();
            // Open search
        }
    }

    /**
     * Logout
     */
    logout() {
        apiClient.logout();
    }

    /**
     * Initialize performance optimizations
     */
    async initializePerformanceOptimizations() {
        try {
            // Initialize performance manager
            if (window.performanceManager) {
                await window.performanceManager.init();

                // Apply device-specific optimizations
                this.applyDeviceOptimizations();

                // Setup performance monitoring
                this.setupPerformanceMonitoring();

                // Initialize image optimization
                this.initializeImageOptimization();

                console.log('Performance optimizations initialized');
            } else {
                console.warn('Performance manager not available');
            }
        } catch (error) {
            console.error('Failed to initialize performance optimizations:', error);
        }
    }

    /**
     * Apply device-specific optimizations
     */
    applyDeviceOptimizations() {
        if (!window.performanceManager) return;

        const capabilities = window.performanceManager.deviceCapabilities;

        // Apply CSS classes based on device capabilities
        if (capabilities.isLowEnd) {
            document.body.classList.add('low-end-device');
        }

        if (capabilities.isHighEnd) {
            document.body.classList.add('high-end-device');
        }

        if (capabilities.isMobile) {
            document.body.classList.add('mobile-optimized');
        } else if (capabilities.isTablet) {
            document.body.classList.add('tablet-optimized');
        } else {
            document.body.classList.add('desktop-optimized');
        }

        // Connection-based optimizations
        if (capabilities.connectionInfo.effectiveType === 'slow-2g' ||
            capabilities.connectionInfo.effectiveType === '2g') {
            document.body.classList.add('slow-connection');
        }

        // Memory optimizations
        if (capabilities.deviceMemory <= 2) {
            document.body.classList.add('memory-optimized');
        }

        // Touch optimizations
        if (capabilities.isMobile || capabilities.isTablet) {
            document.body.classList.add('touch-optimized');
        }

        // Battery optimizations
        if ('getBattery' in navigator) {
            navigator.getBattery().then(battery => {
                if (battery.level <= 0.2) {
                    document.body.classList.add('low-battery');
                }
            });
        }
    }

    /**
     * Initialize image optimization features
     */
    async initializeImageOptimization() {
        try {
            // Import image utilities
            const imageUtils = await import('./utils/imageUtils.js');
            
            // Set up lazy loading for images
            imageUtils.lazyLoadImages('img[data-src]');
            
            // Preload critical images
            const criticalImages = [
                '/images/logo.png',
                '/images/icons/app-icon-192.png',
                '/images/icons/app-icon-512.png'
            ];
            imageUtils.preloadCriticalImages(criticalImages);
            
            console.log('Image optimization initialized');
        } catch (error) {
            console.error('Failed to initialize image optimization:', error);
        }
    }

    /**
     * Setup performance monitoring
     */
    setupPerformanceMonitoring() {
        // Monitor performance metrics periodically
        setInterval(() => {
            this.monitorPerformanceMetrics();
        }, 30000); // Every 30 seconds

        // Monitor memory usage if available
        if ('memory' in performance) {
            setInterval(() => {
                this.monitorMemoryUsage();
            }, 60000); // Every minute
        }
    }

    /**
     * Monitor performance metrics
     */
    monitorPerformanceMetrics() {
        if (!window.performanceManager) return;

        const metrics = window.performanceManager.getPerformanceMetrics();
        if (metrics) {
            // Check Core Web Vitals
            this.checkCoreWebVitals(metrics);

            // Log performance data for analytics
            this.logPerformanceData(metrics);
        }
    }

    /**
     * Check Core Web Vitals
     */
    checkCoreWebVitals(metrics) {
        const { lcp, fid, cls } = metrics;

        // LCP (Largest Contentful Paint) - should be < 2.5s
        if (lcp && lcp > 2500) {
            console.warn('Poor LCP detected:', lcp);
            this.showPerformanceWarning('Slow page loading detected');
        }

        // FID (First Input Delay) - should be < 100ms
        if (fid && fid > 100) {
            console.warn('Poor FID detected:', fid);
            this.showPerformanceWarning('Slow response to user input detected');
        }

        // CLS (Cumulative Layout Shift) - should be < 0.1
        if (cls && cls > 0.1) {
            console.warn('Poor CLS detected:', cls);
            this.showPerformanceWarning('Layout shifts detected');
        }
    }

    /**
     * Monitor memory usage
     */
    monitorMemoryUsage() {
        if (!('memory' in performance)) return;

        const memory = performance.memory;
        const usedPercent = (memory.usedJSHeapSize / memory.totalJSHeapSize) * 100;

        if (usedPercent > 80) {
            console.warn('High memory usage detected:', usedPercent.toFixed(1) + '%');
            this.showPerformanceWarning('High memory usage detected');

            // Trigger garbage collection if available
            if (window.gc) {
                window.gc();
            }
        }
    }

    /**
     * Log performance data
     */
    logPerformanceData(metrics) {
        // Send performance data to analytics (if available)
        if (window.gtag) {
            gtag('event', 'performance_metrics', {
                custom_map: {
                    lcp: metrics.lcp,
                    fid: metrics.fid,
                    cls: metrics.cls,
                    dom_content_loaded: metrics.domContentLoaded,
                    load_complete: metrics.loadComplete
                }
            });
        }

        // Store locally for debugging
        const performanceData = {
            timestamp: new Date().toISOString(),
            metrics: metrics,
            deviceCapabilities: window.performanceManager.deviceCapabilities,
            connectionInfo: window.performanceManager.connectionInfo
        };

        // Store in localStorage (limit to last 10 entries)
        try {
            const existingData = JSON.parse(localStorage.getItem('tpt_performance_data') || '[]');
            existingData.push(performanceData);
            if (existingData.length > 10) {
                existingData.shift(); // Remove oldest
            }
            localStorage.setItem('tpt_performance_data', JSON.stringify(existingData));
        } catch (error) {
            console.error('Failed to store performance data:', error);
        }
    }

    /**
     * Show performance warning
     */
    showPerformanceWarning(message) {
        // Only show warning if not already shown recently
        const lastWarning = localStorage.getItem('tpt_last_performance_warning');
        const now = Date.now();

        if (lastWarning && (now - parseInt(lastWarning)) < 300000) { // 5 minutes
            return;
        }

        localStorage.setItem('tpt_last_performance_warning', now.toString());

        this.showNotification(message + '. The app will continue to optimize performance.', 'warning');
    }

    /**
     * Report performance metrics
     */
    reportPerformanceMetrics() {
        if (!window.performanceManager) return;

        // Report final performance metrics
        const metrics = window.performanceManager.getPerformanceMetrics();
        if (metrics) {
            console.log('Final Performance Report:', metrics);

            // Send final report
            this.logPerformanceData(metrics);

            // Show performance summary to user (if in development)
            if (window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1') {
                this.showPerformanceSummary(metrics);
            }
        }
    }

    /**
     * Show performance summary (development only)
     */
    showPerformanceSummary(metrics) {
        const summary = document.createElement('div');
        summary.id = 'performance-summary';
        summary.style.cssText = `
            position: fixed;
            bottom: 20px;
            right: 20px;
            background: rgba(0, 0, 0, 0.9);
            color: white;
            padding: 15px;
            border-radius: 8px;
            font-size: 12px;
            max-width: 300px;
            z-index: 10000;
            font-family: monospace;
        `;

        summary.innerHTML = `
            <div style="margin-bottom: 10px; font-weight: bold;">Performance Summary</div>
            <div>LCP: ${metrics.lcp ? metrics.lcp.toFixed(0) + 'ms' : 'N/A'}</div>
            <div>FID: ${metrics.fid ? metrics.fid.toFixed(0) + 'ms' : 'N/A'}</div>
            <div>CLS: ${metrics.cls ? metrics.cls.toFixed(3) : 'N/A'}</div>
            <div>Load Time: ${metrics.loadComplete ? metrics.loadComplete.toFixed(0) + 'ms' : 'N/A'}</div>
            <div>Resources: ${metrics.totalResources || 'N/A'}</div>
            <button onclick="this.parentElement.remove()" style="margin-top: 10px; background: #666; border: none; color: white; padding: 5px 10px; border-radius: 4px; cursor: pointer;">Close</button>
        `;

        document.body.appendChild(summary);

        // Auto-remove after 10 seconds
        setTimeout(() => {
            if (summary.parentElement) {
                summary.remove();
            }
        }, 10000);
    }

    /**
     * Initialize accessibility features
     */
    initializeAccessibility() {
        this.setupHighContrastDetection();
        this.setupReducedMotionDetection();
        this.setupKeyboardShortcuts();
        this.setupAccessibilityObservers();

        // Announce app ready to screen readers
        setTimeout(() => {
            this.announceToScreenReader('TPT Transport app is ready', 'polite');
        }, 1000);
    }

    /**
     * Setup ARIA live regions
     */
    setupAriaLiveRegions() {
        // Create live regions for dynamic content
        const liveRegions = [
            { id: 'status-live-region', 'aria-live': 'polite', 'aria-atomic': 'true' },
            { id: 'alert-live-region', 'aria-live': 'assertive', 'aria-atomic': 'true' },
            { id: 'notification-live-region', 'aria-live': 'polite', 'aria-atomic': 'false' }
        ];

        liveRegions.forEach(region => {
            const div = document.createElement('div');
            div.id = region.id;
            div.setAttribute('aria-live', region['aria-live']);
            div.setAttribute('aria-atomic', region['aria-atomic']);
            div.className = 'sr-only';
            document.body.appendChild(div);
        });
    }

    /**
     * Handle navigation keyboard events
     */
    handleNavKeydown(e) {
        const navItems = Array.from(document.querySelectorAll('.nav-link'));
        const currentIndex = navItems.indexOf(e.target);

        switch (e.key) {
            case 'ArrowDown': {
                e.preventDefault();
                const nextIndex = (currentIndex + 1) % navItems.length;
                navItems[nextIndex].focus();
                break;
            }
            case 'ArrowUp': {
                e.preventDefault();
                const prevIndex = currentIndex === 0 ? navItems.length - 1 : currentIndex - 1;
                navItems[prevIndex].focus();
                break;
            }
            case 'Home':
                e.preventDefault();
                navItems[0].focus();
                break;
            case 'End':
                e.preventDefault();
                navItems[navItems.length - 1].focus();
                break;
        }
    }

    /**
     * Handle focus events for accessibility
     */
    handleFocusIn(e) {
        // Remove any existing focus indicators
        document.querySelectorAll('.focus-visible').forEach(el => {
            el.classList.remove('focus-visible');
        });

        // Add focus indicator to current element
        if (e.target.matches('button, a, input, select, textarea, [tabindex]')) {
            e.target.classList.add('focus-visible');
        }
    }

    /**
     * Handle skip link clicks
     */
    handleSkipLink(e) {
        e.preventDefault();
        const targetId = e.target.getAttribute('href').substring(1);
        const targetElement = document.getElementById(targetId);

        if (targetElement) {
            targetElement.focus();
            targetElement.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    /**
     * Announce content to screen readers
     */
    announceToScreenReader(message, priority = 'polite') {
        const liveRegion = document.getElementById(
            priority === 'assertive' ? 'alert-live-region' : 'status-live-region'
        );

        if (liveRegion) {
            liveRegion.textContent = message;
            // Clear after announcement
            setTimeout(() => {
                liveRegion.textContent = '';
            }, 1000);
        }
    }

    /**
     * Enhanced notification with screen reader support
     */
    showAccessibleNotification(message, type = 'info', duration = 3000) {
        // Create notification element
        const notification = document.createElement('div');
        notification.className = `in-app-notification ${type}`;
        notification.setAttribute('role', 'alert');
        notification.setAttribute('aria-live', 'assertive');

        notification.innerHTML = `
            <div class="notification-content">
                <div class="notification-title">${this.getNotificationTitle(type)}</div>
                <div class="notification-body">${message}</div>
                <div class="notification-actions">
                    <button class="notification-action-btn" onclick="this.parentElement.parentElement.parentElement.remove()">Dismiss</button>
                </div>
            </div>
            <button class="notification-close" onclick="this.parentElement.remove()" aria-label="Close notification">×</button>
        `;

        // Add to notification container
        const container = document.querySelector('.notification-container') || this.createNotificationContainer();
        container.appendChild(notification);

        // Announce to screen reader
        this.announceToScreenReader(`${this.getNotificationTitle(type)}: ${message}`, 'assertive');

        // Auto-remove after duration
        setTimeout(() => {
            if (notification.parentElement) {
                notification.remove();
            }
        }, duration);

        // Show notification with animation
        setTimeout(() => {
            notification.classList.add('show');
        }, 100);
    }

    /**
     * Create notification container if it doesn't exist
     */
    createNotificationContainer() {
        const container = document.createElement('div');
        container.className = 'notification-container';
        document.body.appendChild(container);
        return container;
    }

    /**
     * Get notification title based on type
     */
    getNotificationTitle(type) {
        const titles = {
            success: 'Success',
            error: 'Error',
            warning: 'Warning',
            info: 'Information'
        };
        return titles[type] || 'Notification';
    }

    /**
     * Enhanced modal management with accessibility
     */
    showAccessibleModal(modalId, options = {}) {
        const modal = document.getElementById(modalId);
        if (!modal) return;

        // Store previously focused element
        this.previouslyFocusedElement = document.activeElement;

        // Show modal
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');

        // Focus management
        const focusableElements = modal.querySelectorAll(
            'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
        );
        this.modalFocusableElements = Array.from(focusableElements);

        // Focus first focusable element or modal itself
        const firstFocusable = this.modalFocusableElements[0] || modal;
        setTimeout(() => firstFocusable.focus(), 100);

        // Setup keyboard trap
        modal.addEventListener('keydown', this.handleModalKeydown.bind(this));

        // Announce modal opening
        const title = modal.querySelector('[role="heading"], h1, h2, h3, h4, h5, h6');
        if (title) {
            this.announceToScreenReader(`Modal dialog opened: ${title.textContent}`, 'assertive');
        }

        // Prevent body scroll
        document.body.style.overflow = 'hidden';
    }

    /**
     * Close modal with accessibility
     */
    closeAccessibleModal(modalId) {
        const modal = document.getElementById(modalId);
        if (!modal) return;

        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');

        // Restore focus
        if (this.previouslyFocusedElement) {
            this.previouslyFocusedElement.focus();
        }

        // Remove keyboard trap
        modal.removeEventListener('keydown', this.handleModalKeydown.bind(this));

        // Restore body scroll
        document.body.style.overflow = '';
    }

    /**
     * Handle modal keyboard navigation
     */
    handleModalKeydown(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            this.closeAllModals();
            return;
        }

        if (e.key === 'Tab') {
            if (this.modalFocusableElements.length === 0) return;

            const firstElement = this.modalFocusableElements[0];
            const lastElement = this.modalFocusableElements[this.modalFocusableElements.length - 1];

            if (e.shiftKey) {
                // Shift + Tab
                if (document.activeElement === firstElement) {
                    e.preventDefault();
                    lastElement.focus();
                }
            } else {
                // Tab
                if (document.activeElement === lastElement) {
                    e.preventDefault();
                    firstElement.focus();
                }
            }
        }
    }

    /**
     * Enhanced form validation with accessibility
     */
    validateFormWithAccessibility(formId) {
        const form = document.getElementById(formId);
        if (!form) return true;

        const inputs = form.querySelectorAll('input, select, textarea');
        let isValid = true;
        let firstInvalidElement = null;

        inputs.forEach(input => {
            const isInputValid = this.validateInput(input);
            if (!isInputValid) {
                isValid = false;
                if (!firstInvalidElement) {
                    firstInvalidElement = input;
                }
            }
        });

        if (!isValid && firstInvalidElement) {
            firstInvalidElement.focus();
            this.announceToScreenReader('Form contains errors. Please correct the highlighted fields.', 'assertive');
        }

        return isValid;
    }

    /**
     * Validate individual input with accessibility feedback
     */
    validateInput(input) {
        const value = input.value.trim();
        const isRequired = input.hasAttribute('required');
        const minLength = input.getAttribute('minlength');
        const maxLength = input.getAttribute('maxlength');
        const pattern = input.getAttribute('pattern');

        let isValid = true;
        let errorMessage = '';

        // Required validation
        if (isRequired && !value) {
            isValid = false;
            errorMessage = `${this.getFieldLabel(input)} is required.`;
        }

        // Length validation
        if (value && minLength && value.length < parseInt(minLength)) {
            isValid = false;
            errorMessage = `${this.getFieldLabel(input)} must be at least ${minLength} characters.`;
        }

        if (value && maxLength && value.length > parseInt(maxLength)) {
            isValid = false;
            errorMessage = `${this.getFieldLabel(input)} must not exceed ${maxLength} characters.`;
        }

        // Pattern validation
        if (value && pattern && !new RegExp(pattern).test(value)) {
            isValid = false;
            errorMessage = `${this.getFieldLabel(input)} format is invalid.`;
        }

        // Update input state
        input.setAttribute('aria-invalid', !isValid);
        if (!isValid) {
            input.setAttribute('aria-describedby', `${input.id}-error`);
            this.showFieldError(input, errorMessage);
        } else {
            input.removeAttribute('aria-describedby');
            this.hideFieldError(input);
        }

        return isValid;
    }

    /**
     * Get field label for accessibility messages
     */
    getFieldLabel(input) {
        // Try to find associated label
        const label = document.querySelector(`label[for="${input.id}"]`);
        if (label) {
            return label.textContent.trim();
        }

        // Try to find placeholder
        if (input.placeholder) {
            return input.placeholder;
        }

        // Use input name or id as fallback
        return input.name || input.id || 'This field';
    }

    /**
     * Show field error with accessibility
     */
    showFieldError(input, message) {
        // Remove existing error
        this.hideFieldError(input);

        // Create error element
        const errorElement = document.createElement('div');
        errorElement.id = `${input.id}-error`;
        errorElement.className = 'field-error';
        errorElement.setAttribute('role', 'alert');
        errorElement.setAttribute('aria-live', 'polite');
        errorElement.textContent = message;

        // Insert after input
        input.parentNode.insertBefore(errorElement, input.nextSibling);

        // Add error styling to input
        input.classList.add('error');
    }

    /**
     * Hide field error
     */
    hideFieldError(input) {
        const errorElement = document.getElementById(`${input.id}-error`);
        if (errorElement) {
            errorElement.remove();
        }
        input.classList.remove('error');
    }

    /**
     * Setup keyboard shortcuts with accessibility
     */
    setupKeyboardShortcuts() {
        const shortcuts = [
            { key: 'h', ctrlKey: true, description: 'Show help' },
            { key: 's', ctrlKey: true, description: 'Focus search' },
            { key: 'n', ctrlKey: true, description: 'New ticket (on support page)' },
            { key: '/', description: 'Focus search' }
        ];

        // Announce available shortcuts
        this.announceKeyboardShortcuts(shortcuts);
    }

    /**
     * Announce keyboard shortcuts to screen readers
     */
    announceKeyboardShortcuts(shortcuts) {
        const shortcutText = shortcuts.map(shortcut => {
            const modifier = shortcut.ctrlKey ? 'Ctrl+' : '';
            return `${modifier}${shortcut.key.toUpperCase()}: ${shortcut.description}`;
        }).join(', ');

        this.announceToScreenReader(`Available keyboard shortcuts: ${shortcutText}`, 'polite');
    }

    /**
     * Handle enhanced keyboard shortcuts
     */
    handleEnhancedKeyboard(e) {
        // Call original keyboard handler
        this.handleKeyboard(e);

        // Additional shortcuts
        if (e.ctrlKey || e.metaKey) {
            switch (e.key.toLowerCase()) {
                case 'h':
                    e.preventDefault();
                    this.showHelp();
                    break;
                case 's':
                    e.preventDefault();
                    this.focusSearch();
                    break;
                case 'n':
                    e.preventDefault();
                    if (document.getElementById('support-page').classList.contains('active')) {
                        this.showNewTicketModal();
                    }
                    break;
            }
        } else if (e.key === '/') {
            e.preventDefault();
            this.focusSearch();
        }
    }

    /**
     * Show help dialog
     */
    showHelp() {
        const helpContent = `
            <h3>Keyboard Shortcuts</h3>
            <ul>
                <li><kbd>Ctrl+H</kbd> - Show this help</li>
                <li><kbd>Ctrl+S</kbd> - Focus search</li>
                <li><kbd>Ctrl+N</kbd> - New ticket (on support page)</li>
                <li><kbd>/</kbd> - Focus search</li>
                <li><kbd>Escape</kbd> - Close modals</li>
                <li><kbd>Tab</kbd> - Navigate between elements</li>
            </ul>
            <h3>Navigation</h3>
            <ul>
                <li>Use arrow keys to navigate menus</li>
                <li>Use Enter or Space to activate buttons</li>
                <li>Use Home/End to jump to first/last items</li>
            </ul>
        `;

        this.showAccessibleModal('help-modal', { content: helpContent });
    }

    /**
     * Focus search input
     */
    focusSearch() {
        const searchInputs = document.querySelectorAll('input[type="search"], #kb-search, #ticket-search');
        if (searchInputs.length > 0) {
            searchInputs[0].focus();
            this.announceToScreenReader('Search input focused', 'polite');
        }
    }

    /**
     * Setup high contrast mode detection
     */
    setupHighContrastDetection() {
        // Detect high contrast mode
        const testElement = document.createElement('div');
        testElement.style.position = 'absolute';
        testElement.style.left = '-9999px';
        testElement.style.backgroundColor = 'rgb(31, 41, 55)';
        testElement.style.color = 'rgb(156, 163, 175)';
        document.body.appendChild(testElement);

        const computedStyle = window.getComputedStyle(testElement);
        const isHighContrast = computedStyle.backgroundColor === computedStyle.color;

        document.body.appendChild(testElement);

        if (isHighContrast) {
            document.body.classList.add('high-contrast');
            this.announceToScreenReader('High contrast mode detected', 'polite');
        }

        testElement.remove();
    }

    /**
     * Setup reduced motion detection
     */
    setupReducedMotionDetection() {
        const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (prefersReducedMotion) {
            document.body.classList.add('reduced-motion');
            this.announceToScreenReader('Reduced motion mode enabled', 'polite');
        }
    }

    /**
     * Enhanced error handling with accessibility
     */
    showAccessibleError(message, options = {}) {
        const {
            title = 'Error',
            actions = [{ text: 'Retry', action: () => location.reload() }, { text: 'Close', action: () => {} }]
        } = options;

        // Create error dialog
        const errorDialog = document.createElement('div');
        errorDialog.className = 'error-dialog';
        errorDialog.setAttribute('role', 'alertdialog');
        errorDialog.setAttribute('aria-labelledby', 'error-title');
        errorDialog.setAttribute('aria-describedby', 'error-message');

        errorDialog.innerHTML = `
            <div class="error-header">
                <h2 id="error-title">${title}</h2>
            </div>
            <div class="error-body">
                <p id="error-message">${message}</p>
            </div>
            <div class="error-actions">
                ${actions.map((action, index) =>
                    `<button class="btn ${index === 0 ? 'primary' : 'secondary'}" onclick="${action.action.toString()}">${action.text}</button>`
                ).join('')}
            </div>
        `;

        document.body.appendChild(errorDialog);

        // Focus first action button
        const firstButton = errorDialog.querySelector('button');
        if (firstButton) {
            setTimeout(() => firstButton.focus(), 100);
        }

        // Announce error
        this.announceToScreenReader(`${title}: ${message}`, 'assertive');
    }

    /**
     * Setup accessibility observers
     */
    setupAccessibilityObservers() {
        // Observe dynamic content changes
        const observer = new MutationObserver((mutations) => {
            mutations.forEach((mutation) => {
                if (mutation.type === 'childList' && mutation.addedNodes.length > 0) {
                    // Announce new content to screen readers
                    const addedContent = Array.from(mutation.addedNodes)
                        .filter(node => node.nodeType === Node.ELEMENT_NODE)
                        .map(node => node.textContent.trim())
                        .join(' ');

                    if (addedContent) {
                        this.announceToScreenReader(`New content added: ${addedContent}`, 'polite');
                    }
                }
            });
        });

        // Observe main content area
        const mainContent = document.getElementById('main-content');
        if (mainContent) {
            observer.observe(mainContent, {
                childList: true,
                subtree: true
            });
        }
    }
}

// Global functions for HTML event handlers
function closeQRModal() {
    if (window.app) window.app.closeQRModal();
}

function closeAddFundsModal() {
    if (window.app) window.app.closeAddFundsModal();
}

function processManualQRCode() {
    const code = document.getElementById('manual-qr-code').value;
    if (code && window.app) {
        console.log('Processing QR code:', code);
        // Process the QR code
    }
}

function processAddFunds() {
    if (window.app) window.app.processAddFunds();
}

function updateApp() {
    if (window.app) {
        window.location.reload();
    }
}

function dismissUpdate() {
    document.getElementById('update-prompt').style.display = 'none';
}

// Support modal functions
function closeNewTicketModal() {
    if (window.app) window.app.closeNewTicketModal();
}

function closeTicketDetailModal() {
    if (window.app) window.app.closeTicketDetailModal();
}

function closeRateTicketModal() {
    if (window.app) window.app.closeRateTicketModal();
}

// Initialize app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    window.app = new TPTApp();
});

// Export for use in other modules
window.TPTApp = TPTApp;
