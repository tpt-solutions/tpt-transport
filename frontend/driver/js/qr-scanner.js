/**
 * QR Code Scanner for TPT Driver App
 * Handles QR code scanning and processing
 */

class QRScanner {
    constructor(videoElementId = 'qr-reader', onScan = null, onError = null) {
        this.videoElementId = videoElementId;
        this.onScan = onScan;
        this.onError = onError;
        this.stream = null;
        this.scanning = false;
        this.canvas = null;
        this.canvasContext = null;
        this.scanInterval = null;
    }

    /**
     * Initialize QR scanner
     */
    async init() {
        try {
            // Check if getUserMedia is supported
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                throw new Error('Camera access not supported');
            }

            // Get camera stream
            this.stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: 'environment', // Use back camera
                    width: { ideal: 640 },
                    height: { ideal: 480 }
                }
            });

            const videoElement = document.getElementById(this.videoElementId);
            if (!videoElement) {
                throw new Error('Video element not found');
            }

            videoElement.srcObject = this.stream;
            videoElement.play();

            // Create canvas for processing
            this.canvas = document.createElement('canvas');
            this.canvasContext = this.canvas.getContext('2d');

            return true;
        } catch (error) {
            console.error('Failed to initialize QR scanner:', error);
            if (this.onError) {
                this.onError(error);
            }
            return false;
        }
    }

    /**
     * Start scanning for QR codes
     */
    startScanning() {
        if (this.scanning) return;

        this.scanning = true;

        // Scan every 500ms
        this.scanInterval = setInterval(() => {
            this.scanFrame();
        }, 500);
    }

    /**
     * Stop scanning
     */
    stopScanning() {
        this.scanning = false;

        if (this.scanInterval) {
            clearInterval(this.scanInterval);
            this.scanInterval = null;
        }
    }

    /**
     * Scan current video frame for QR codes
     */
    scanFrame() {
        if (!this.scanning || !this.canvas || !this.canvasContext) return;

        const videoElement = document.getElementById(this.videoElementId);
        if (!videoElement || videoElement.readyState !== videoElement.HAVE_ENOUGH_DATA) {
            return;
        }

        // Draw video frame to canvas
        this.canvas.width = videoElement.videoWidth;
        this.canvas.height = videoElement.videoHeight;
        this.canvasContext.drawImage(videoElement, 0, 0, this.canvas.width, this.canvas.height);

        // Get image data
        const imageData = this.canvasContext.getImageData(0, 0, this.canvas.width, this.canvas.height);

        // Try to decode QR code
        const code = this.decodeQRCode(imageData);

        if (code) {
            this.stopScanning();
            if (this.onScan) {
                this.onScan(code);
            }
        }
    }

    /**
     * Decode QR code from image data
     * This is a simplified implementation - in production, use a proper QR library
     */
    decodeQRCode(imageData) {
        // This is a placeholder implementation
        // In a real app, you would use a library like jsQR or quaggaJS

        // For demo purposes, we'll simulate QR detection
        // In production, integrate with a proper QR scanning library

        // Simulate random QR detection for demo
        if (Math.random() < 0.05) { // 5% chance per scan
            return this.generateMockQRCode();
        }

        return null;
    }

    /**
     * Generate mock QR code for testing
     */
    generateMockQRCode() {
        const mockCodes = [
            'PASSENGER_12345',
            'PASSENGER_67890',
            'PASSENGER_11111',
            'PASSENGER_22222'
        ];

        return mockCodes[Math.floor(Math.random() * mockCodes.length)];
    }

    /**
     * Process scanned QR code
     */
    async processQRCode(qrData) {
        try {
            // Extract passenger ID from QR data
            const passengerId = this.extractPassengerId(qrData);

            if (!passengerId) {
                throw new Error('Invalid QR code format');
            }

            // Process the QR code through API
            const result = await apiClient.processQRCode(qrData);

            return result;
        } catch (error) {
            console.error('Failed to process QR code:', error);
            throw error;
        }
    }

    /**
     * Extract passenger ID from QR data
     */
    extractPassengerId(qrData) {
        // Handle different QR code formats
        if (qrData.startsWith('PASSENGER_')) {
            return qrData.replace('PASSENGER_', '');
        }

        // Try to parse as JSON
        try {
            const parsed = JSON.parse(qrData);
            return parsed.passenger_id || parsed.id;
        } catch (e) {
            // Assume it's a direct ID
            return qrData;
        }
    }

    /**
     * Cleanup resources
     */
    destroy() {
        this.stopScanning();

        if (this.stream) {
            this.stream.getTracks().forEach(track => track.stop());
            this.stream = null;
        }

        if (this.canvas) {
            this.canvas.remove();
            this.canvas = null;
            this.canvasContext = null;
        }
    }

    /**
     * Check if camera is available
     */
    static async isCameraAvailable() {
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            return devices.some(device => device.kind === 'videoinput');
        } catch (error) {
            console.error('Failed to check camera availability:', error);
            return false;
        }
    }

    /**
     * Request camera permission
     */
    static async requestCameraPermission() {
        try {
            await navigator.mediaDevices.getUserMedia({ video: true });
            return true;
        } catch (error) {
            console.error('Camera permission denied:', error);
            return false;
        }
    }
}

// Global QR scanner instance
let qrScanner = null;

/**
 * Initialize QR scanner with default settings
 */
function initQRScanner(onScan, onError) {
    const videoElement = document.getElementById('qr-reader');

    if (!videoElement) {
        console.error('QR reader element not found');
        return null;
    }

    qrScanner = new QRScanner('qr-reader', onScan, onError);
    return qrScanner;
}

/**
 * Start QR scanning
 */
async function startQRScanning() {
    if (!qrScanner) {
        console.error('QR scanner not initialized');
        return false;
    }

    const initialized = await qrScanner.init();
    if (initialized) {
        qrScanner.startScanning();
        return true;
    }

    return false;
}

/**
 * Stop QR scanning
 */
function stopQRScanning() {
    if (qrScanner) {
        qrScanner.stopScanning();
    }
}

/**
 * Process manual QR code input
 */
async function processManualQRCode() {
    const input = document.getElementById('manual-qr-code');
    if (!input || !input.value.trim()) {
        alert('Please enter a QR code');
        return;
    }

    const qrData = input.value.trim();

    try {
        if (window.driverApp) {
            await window.driverApp.processQRCode(qrData);
        } else {
            console.error('Driver app not available');
        }
    } catch (error) {
        console.error('Failed to process manual QR code:', error);
        alert('Failed to process QR code. Please try again.');
    }
}

// Export for use in other modules
window.QRScanner = QRScanner;
window.initQRScanner = initQRScanner;
window.startQRScanning = startQRScanning;
window.stopQRScanning = stopQRScanning;
window.processManualQRCode = processManualQRCode;
