/**
 * PWA Install Prompt Manager
 * Handles intelligent PWA install prompts and user experience optimization
 */

class PWAInstallManager {
    constructor() {
        this.deferredPrompt = null;
        this.isInstalled = false;
        this.installPromptShown = false;
        this.userChoice = null;

        this.init();
    }

    /**
     * Initialize PWA install management
     */
    init() {
        // Check if already installed
        this.checkIfInstalled();

        // Listen for install prompt
        window.addEventListener('beforeinstallprompt', (e) => {
            console.log('PWA install prompt available');
            e.preventDefault();
            this.deferredPrompt = e;

            // Show install prompt based on user behavior
            this.handleInstallPrompt();
        });

        // Listen for successful installation
        window.addEventListener('appinstalled', (e) => {
            console.log('PWA installed successfully');
            this.isInstalled = true;
            this.trackInstallEvent('installed');

            // Hide install UI
            this.hideInstallUI();

            // Show success feedback
            this.showInstallSuccess();
        });

        // Track user engagement for smart prompting
        this.trackUserEngagement();
    }

    /**
     * Check if PWA is already installed
     */
    checkIfInstalled() {
        // Check for standalone mode
        if (window.matchMedia('(display-mode: standalone)').matches ||
            window.navigator.standalone === true) {
            this.isInstalled = true;
            console.log('PWA is already installed');
            return;
        }

        // Check localStorage for previous install
        const installTracked = localStorage.getItem('pwa-install-tracked');
        if (installTracked === 'installed') {
            this.isInstalled = true;
        }
    }

    /**
     * Handle install prompt based on user behavior and context
     */
    handleInstallPrompt() {
        if (this.isInstalled || this.installPromptShown) {
            return;
        }

        // Smart prompting based on engagement
        const engagement = this.getUserEngagement();

        if (this.shouldShowInstallPrompt(engagement)) {
            this.showInstallPrompt();
        }
    }

    /**
     * Get user engagement metrics
     */
    getUserEngagement() {
        const engagement = {
            pageViews: parseInt(localStorage.getItem('pwa-page-views') || '0'),
            sessionTime: parseInt(localStorage.getItem('pwa-session-time') || '0'),
            returnVisits: parseInt(localStorage.getItem('pwa-return-visits') || '0'),
            lastVisit: localStorage.getItem('pwa-last-visit'),
            interactions: parseInt(localStorage.getItem('pwa-interactions') || '0')
        };

        return engagement;
    }

    /**
     * Determine if install prompt should be shown
     */
    shouldShowInstallPrompt(engagement) {
        const now = Date.now();
        const lastPrompt = localStorage.getItem('pwa-last-prompt');
        const promptCooldown = 7 * 24 * 60 * 60 * 1000; // 7 days

        // Don't show if recently prompted
        if (lastPrompt && (now - parseInt(lastPrompt)) < promptCooldown) {
            return false;
        }

        // Show based on engagement thresholds
        const shouldShow =
            engagement.pageViews >= 3 ||           // Visited 3+ pages
            engagement.sessionTime >= 300000 ||    // Spent 5+ minutes
            engagement.returnVisits >= 2 ||        // Returned 2+ times
            engagement.interactions >= 5;          // 5+ interactions

        return shouldShow;
    }

    /**
     * Show intelligent install prompt
     */
    showInstallPrompt() {
        if (!this.deferredPrompt) return;

        this.installPromptShown = true;
        localStorage.setItem('pwa-last-prompt', Date.now().toString());

        // Create custom install UI
        this.createInstallUI();

        // Track prompt shown
        this.trackInstallEvent('prompt_shown');
    }

    /**
     * Create custom install UI
     */
    createInstallUI() {
        const installUI = document.createElement('div');
        installUI.id = 'pwa-install-prompt';
        installUI.className = 'pwa-install-prompt';
        installUI.innerHTML = `
            <div class="install-content">
                <div class="install-icon">
                    <img src="/icons/icon-192.png" alt="TPT Transport" />
                </div>
                <div class="install-text">
                    <h3>Add TPT Transport to Home Screen</h3>
                    <p>Get instant access to trips, routes, and real-time updates</p>
                </div>
                <div class="install-actions">
                    <button class="install-btn" id="install-now">Install</button>
                    <button class="dismiss-btn" id="install-later">Maybe Later</button>
                </div>
            </div>
        `;

        document.body.appendChild(installUI);

        // Add event listeners
        document.getElementById('install-now').addEventListener('click', () => {
            this.installPWA();
        });

        document.getElementById('install-later').addEventListener('click', () => {
            this.dismissInstall();
        });

        // Auto-hide after 30 seconds
        setTimeout(() => {
            if (installUI.parentNode) {
                this.hideInstallUI();
            }
        }, 30000);
    }

    /**
     * Install the PWA
     */
    async installPWA() {
        if (!this.deferredPrompt) return;

        try {
            this.deferredPrompt.prompt();
            this.userChoice = await this.deferredPrompt.userChoice;

            if (this.userChoice.outcome === 'accepted') {
                console.log('User accepted PWA install');
                this.trackInstallEvent('accepted');
            } else {
                console.log('User dismissed PWA install');
                this.trackInstallEvent('dismissed');
            }

            this.deferredPrompt = null;
            this.hideInstallUI();

        } catch (error) {
            console.error('Error during PWA install:', error);
            this.trackInstallEvent('error');
        }
    }

    /**
     * Dismiss install prompt
     */
    dismissInstall() {
        this.trackInstallEvent('dismissed');
        this.hideInstallUI();
    }

    /**
     * Hide install UI
     */
    hideInstallUI() {
        const installUI = document.getElementById('pwa-install-prompt');
        if (installUI) {
            installUI.remove();
        }
    }

    /**
     * Show install success feedback
     */
    showInstallSuccess() {
        const successUI = document.createElement('div');
        successUI.id = 'pwa-install-success';
        successUI.className = 'pwa-install-success';
        successUI.innerHTML = `
            <div class="success-content">
                <div class="success-icon">✅</div>
                <div class="success-text">
                    <h4>TPT Transport Installed!</h4>
                    <p>Find it on your home screen for quick access.</p>
                </div>
            </div>
        `;

        document.body.appendChild(successUI);

        // Auto-hide after 5 seconds
        setTimeout(() => {
            if (successUI.parentNode) {
                successUI.remove();
            }
        }, 5000);
    }

    /**
     * Track user engagement for smart prompting
     */
    trackUserEngagement() {
        // Track page views
        let pageViews = parseInt(localStorage.getItem('pwa-page-views') || '0');
        pageViews++;
        localStorage.setItem('pwa-page-views', pageViews.toString());

        // Track session time
        const sessionStart = sessionStorage.getItem('pwa-session-start');
        if (!sessionStart) {
            sessionStorage.setItem('pwa-session-start', Date.now().toString());
        }

        // Update session time every minute
        setInterval(() => {
            const start = parseInt(sessionStorage.getItem('pwa-session-start') || '0');
            if (start) {
                const sessionTime = Date.now() - start;
                localStorage.setItem('pwa-session-time', sessionTime.toString());
            }
        }, 60000);

        // Track return visits
        const lastVisit = localStorage.getItem('pwa-last-visit');
        const now = new Date().toISOString().split('T')[0]; // Today's date

        if (lastVisit !== now) {
            if (lastVisit) {
                let returnVisits = parseInt(localStorage.getItem('pwa-return-visits') || '0');
                returnVisits++;
                localStorage.setItem('pwa-return-visits', returnVisits.toString());
            }
            localStorage.setItem('pwa-last-visit', now);
        }

        // Track interactions
        document.addEventListener('click', () => {
            let interactions = parseInt(localStorage.getItem('pwa-interactions') || '0');
            interactions++;
            localStorage.setItem('pwa-interactions', interactions.toString());
        }, { passive: true });
    }

    /**
     * Track install-related events
     */
    trackInstallEvent(event) {
        console.log('PWA Install Event:', event);

        // Send to analytics if available
        if (window.gtag) {
            gtag('event', 'pwa_install', {
                event_category: 'pwa',
                event_label: event
            });
        }

        // Store event locally
        const events = JSON.parse(localStorage.getItem('pwa-install-events') || '[]');
        events.push({
            event: event,
            timestamp: Date.now()
        });

        // Keep only last 10 events
        if (events.length > 10) {
            events.shift();
        }

        localStorage.setItem('pwa-install-events', JSON.stringify(events));

        // Mark as installed if successful
        if (event === 'installed') {
            localStorage.setItem('pwa-install-tracked', 'installed');
        }
    }

    /**
     * Get install statistics
     */
    getInstallStats() {
        const events = JSON.parse(localStorage.getItem('pwa-install-events') || '[]');
        const stats = {
            prompts: 0,
            accepted: 0,
            dismissed: 0,
            installed: 0,
            errors: 0
        };

        events.forEach(event => {
            if (event.event in stats) {
                stats[event.event]++;
            }
        });

        return stats;
    }

    /**
     * Force show install prompt (for testing)
     */
    forceShowInstall() {
        if (this.deferredPrompt) {
            this.showInstallPrompt();
        } else {
            console.log('No deferred prompt available. Try refreshing the page.');
        }
    }

    /**
     * Reset install tracking (for testing)
     */
    resetTracking() {
        const keys = Object.keys(localStorage).filter(key => key.startsWith('pwa-'));
        keys.forEach(key => localStorage.removeItem(key));

        const sessionKeys = Object.keys(sessionStorage).filter(key => key.startsWith('pwa-'));
        sessionKeys.forEach(key => sessionStorage.removeItem(key));

        console.log('PWA tracking reset');
    }
}

// CSS for install prompts
const installStyles = `
.pwa-install-prompt {
    position: fixed;
    bottom: 20px;
    left: 20px;
    right: 20px;
    background: white;
    border-radius: 12px;
    box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15);
    z-index: 1000;
    max-width: 400px;
    margin: 0 auto;
    border: 1px solid #e0e0e0;
    animation: slideUp 0.3s ease-out;
}

.install-content {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px;
}

.install-icon img {
    width: 48px;
    height: 48px;
    border-radius: 8px;
}

.install-text h3 {
    margin: 0 0 4px 0;
    font-size: 16px;
    font-weight: 600;
    color: #212121;
}

.install-text p {
    margin: 0;
    font-size: 14px;
    color: #757575;
    line-height: 1.4;
}

.install-actions {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-left: auto;
}

.install-btn {
    background: #2196F3;
    color: white;
    border: none;
    padding: 8px 16px;
    border-radius: 6px;
    font-size: 14px;
    font-weight: 500;
    cursor: pointer;
    transition: background-color 0.2s;
}

.install-btn:hover {
    background: #1976D2;
}

.dismiss-btn {
    background: transparent;
    color: #757575;
    border: 1px solid #e0e0e0;
    padding: 6px 12px;
    border-radius: 6px;
    font-size: 12px;
    cursor: pointer;
    transition: all 0.2s;
}

.dismiss-btn:hover {
    background: #f5f5f5;
    border-color: #bdbdbd;
}

.pwa-install-success {
    position: fixed;
    bottom: 20px;
    left: 20px;
    right: 20px;
    background: #4CAF50;
    color: white;
    border-radius: 12px;
    padding: 16px;
    z-index: 1000;
    max-width: 400px;
    margin: 0 auto;
    box-shadow: 0 4px 20px rgba(76, 175, 80, 0.3);
    animation: slideUp 0.3s ease-out;
}

.success-content {
    display: flex;
    align-items: center;
    gap: 12px;
}

.success-icon {
    font-size: 24px;
}

.success-text h4 {
    margin: 0 0 4px 0;
    font-size: 16px;
    font-weight: 600;
}

.success-text p {
    margin: 0;
    font-size: 14px;
    opacity: 0.9;
}

@keyframes slideUp {
    from {
        transform: translateY(100px);
        opacity: 0;
    }
    to {
        transform: translateY(0);
        opacity: 1;
    }
}

@media (max-width: 480px) {
    .pwa-install-prompt,
    .pwa-install-success {
        left: 10px;
        right: 10px;
        bottom: 10px;
    }

    .install-content {
        flex-direction: column;
        text-align: center;
        gap: 16px;
    }

    .install-actions {
        margin-left: 0;
        width: 100%;
    }

    .install-actions {
        flex-direction: row;
        justify-content: center;
    }

    .install-btn,
    .dismiss-btn {
        flex: 1;
        max-width: 120px;
    }
}
`;

// Add styles to document
const styleSheet = document.createElement('style');
styleSheet.textContent = installStyles;
document.head.appendChild(styleSheet);

// Initialize PWA install manager
window.pwaInstallManager = new PWAInstallManager();

// Export for use in other modules
window.PWAInstallManager = PWAInstallManager;
