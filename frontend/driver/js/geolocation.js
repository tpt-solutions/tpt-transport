/**
 * Geolocation Manager for TPT Driver App
 * Handles GPS tracking, location updates, and geofencing
 */

class GeolocationManager {
    constructor(options = {}) {
        this.options = {
            enableHighAccuracy: true,
            timeout: 10000,
            maximumAge: 30000,
            updateInterval: 30000, // 30 seconds
            ...options
        };

        this.watchId = null;
        this.currentPosition = null;
        this.lastUpdate = null;
        this.isTracking = false;
        this.onLocationUpdate = null;
        this.onError = null;
        this.updateInterval = null;
    }

    /**
     * Check if geolocation is supported
     */
    static isSupported() {
        return 'geolocation' in navigator;
    }

    /**
     * Request location permission
     */
    static async requestPermission() {
        if (!this.isSupported()) {
            throw new Error('Geolocation is not supported');
        }

        try {
            const result = await navigator.permissions.query({ name: 'geolocation' });
            return result.state;
        } catch (error) {
            console.error('Failed to check geolocation permission:', error);
            return 'denied';
        }
    }

    /**
     * Get current position
     */
    async getCurrentPosition() {
        return new Promise((resolve, reject) => {
            if (!GeolocationManager.isSupported()) {
                reject(new Error('Geolocation is not supported'));
                return;
            }

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    this.currentPosition = position;
                    this.lastUpdate = Date.now();
                    resolve(position);
                },
                (error) => {
                    console.error('Failed to get current position:', error);
                    reject(error);
                },
                this.options
            );
        });
    }

    /**
     * Start location tracking
     */
    startTracking(onLocationUpdate = null, onError = null) {
        if (this.isTracking) return;

        this.onLocationUpdate = onLocationUpdate;
        this.onError = onError;
        this.isTracking = true;

        // Start watching position
        this.watchId = navigator.geolocation.watchPosition(
            (position) => this.handlePositionUpdate(position),
            (error) => this.handlePositionError(error),
            this.options
        );

        // Also start periodic updates for more reliable tracking
        this.updateInterval = setInterval(() => {
            this.sendLocationUpdate();
        }, this.options.updateInterval);

        console.log('Location tracking started');
    }

    /**
     * Stop location tracking
     */
    stopTracking() {
        if (!this.isTracking) return;

        if (this.watchId) {
            navigator.geolocation.clearWatch(this.watchId);
            this.watchId = null;
        }

        if (this.updateInterval) {
            clearInterval(this.updateInterval);
            this.updateInterval = null;
        }

        this.isTracking = false;
        this.onLocationUpdate = null;
        this.onError = null;

        console.log('Location tracking stopped');
    }

    /**
     * Handle position update
     */
    handlePositionUpdate(position) {
        this.currentPosition = position;
        this.lastUpdate = Date.now();

        // Send location update to server
        this.sendLocationUpdate();

        // Call callback if provided
        if (this.onLocationUpdate) {
            this.onLocationUpdate(position);
        }
    }

    /**
     * Handle position error
     */
    handlePositionError(error) {
        console.error('Geolocation error:', error);

        // Call error callback if provided
        if (this.onError) {
            this.onError(error);
        }

        // Show user-friendly error message
        this.showLocationError(error);
    }

    /**
     * Send location update to server
     */
    async sendLocationUpdate() {
        if (!this.currentPosition || !window.apiClient) return;

        try {
            const locationData = {
                latitude: this.currentPosition.coords.latitude,
                longitude: this.currentPosition.coords.longitude,
                accuracy: this.currentPosition.coords.accuracy,
                altitude: this.currentPosition.coords.altitude,
                heading: this.currentPosition.coords.heading,
                speed: this.currentPosition.coords.speed,
                timestamp: this.currentPosition.timestamp
            };

            await apiClient.updateDriverLocation(locationData);

        } catch (error) {
            console.error('Failed to send location update:', error);
        }
    }

    /**
     * Show location error to user
     */
    showLocationError(error) {
        let message = 'Location error occurred';

        switch (error.code) {
            case error.PERMISSION_DENIED:
                message = 'Location access denied. Please enable location services.';
                break;
            case error.POSITION_UNAVAILABLE:
                message = 'Location information unavailable.';
                break;
            case error.TIMEOUT:
                message = 'Location request timed out.';
                break;
        }

        // Show notification
        if (window.driverApp) {
            window.driverApp.showNotification(message, 'error');
        } else {
            alert(message);
        }
    }

    /**
     * Calculate distance between two points
     */
    static calculateDistance(lat1, lon1, lat2, lon2) {
        const R = 6371; // Earth's radius in kilometers
        const dLat = (lat2 - lat1) * Math.PI / 180;
        const dLon = (lon2 - lon1) * Math.PI / 180;
        const a =
            Math.sin(dLat/2) * Math.sin(dLat/2) +
            Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
            Math.sin(dLon/2) * Math.sin(dLon/2);
        const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
        return R * c;
    }

    /**
     * Check if point is within geofence
     */
    static isWithinGeofence(pointLat, pointLon, centerLat, centerLon, radiusKm) {
        const distance = this.calculateDistance(pointLat, pointLon, centerLat, centerLon);
        return distance <= radiusKm;
    }

    /**
     * Get address from coordinates (reverse geocoding)
     */
    async reverseGeocode(lat, lon) {
        try {
            // Using a free geocoding service (you might want to use a paid service for production)
            const response = await fetch(`https://api.bigdatacloud.net/data/reverse-geocode-client?latitude=${lat}&longitude=${lon}&localityLanguage=en`);
            const data = await response.json();

            return {
                address: data.localityInfo?.administrative?.[2]?.name || data.city || 'Unknown',
                city: data.city || 'Unknown',
                country: data.countryName || 'Unknown',
                postalCode: data.postcode || '',
                fullAddress: data.localityInfo?.informative?.[0]?.description || `${lat}, ${lon}`
            };
        } catch (error) {
            console.error('Reverse geocoding failed:', error);
            return {
                address: 'Unknown',
                city: 'Unknown',
                country: 'Unknown',
                postalCode: '',
                fullAddress: `${lat}, ${lon}`
            };
        }
    }

    /**
     * Get coordinates from address (geocoding)
     */
    async geocode(address) {
        try {
            // Using a free geocoding service
            const response = await fetch(`https://api.bigdatacloud.net/data/geocode-client?q=${encodeURIComponent(address)}`);
            const data = await response.json();

            if (data.length > 0) {
                const location = data[0];
                return {
                    latitude: location.latitude,
                    longitude: location.longitude,
                    accuracy: 'approximate'
                };
            }

            throw new Error('Address not found');
        } catch (error) {
            console.error('Geocoding failed:', error);
            throw error;
        }
    }

    /**
     * Monitor geofence
     */
    monitorGeofence(centerLat, centerLon, radiusKm, onEnter = null, onExit = null) {
        let isInside = false;

        const checkGeofence = (position) => {
            const currentlyInside = GeolocationManager.isWithinGeofence(
                position.coords.latitude,
                position.coords.longitude,
                centerLat,
                centerLon,
                radiusKm
            );

            if (currentlyInside !== isInside) {
                isInside = currentlyInside;

                if (isInside && onEnter) {
                    onEnter(position);
                } else if (!isInside && onExit) {
                    onExit(position);
                }
            }
        };

        // Start monitoring
        this.startTracking(checkGeofence, this.onError);

        // Return function to stop monitoring
        return () => {
            this.stopTracking();
        };
    }

    /**
     * Get location accuracy level
     */
    getAccuracyLevel() {
        if (!this.currentPosition) return 'unknown';

        const accuracy = this.currentPosition.coords.accuracy;

        if (accuracy <= 10) return 'excellent';
        if (accuracy <= 50) return 'good';
        if (accuracy <= 100) return 'fair';
        return 'poor';
    }

    /**
     * Get location status
     */
    getLocationStatus() {
        return {
            isTracking: this.isTracking,
            hasPosition: !!this.currentPosition,
            lastUpdate: this.lastUpdate,
            accuracy: this.currentPosition?.coords?.accuracy,
            accuracyLevel: this.getAccuracyLevel(),
            latitude: this.currentPosition?.coords?.latitude,
            longitude: this.currentPosition?.coords?.longitude,
            speed: this.currentPosition?.coords?.speed,
            heading: this.currentPosition?.coords?.heading
        };
    }

    /**
     * Export location history
     */
    exportLocationHistory(startTime, endTime) {
        // This would typically fetch location history from the server
        // For now, return current position if available
        if (!this.currentPosition) return null;

        return [{
            timestamp: this.currentPosition.timestamp,
            latitude: this.currentPosition.coords.latitude,
            longitude: this.currentPosition.coords.longitude,
            accuracy: this.currentPosition.coords.accuracy,
            speed: this.currentPosition.coords.speed,
            heading: this.currentPosition.coords.heading
        }];
    }
}

// Global geolocation manager instance
let geolocationManager = null;

/**
 * Initialize geolocation manager
 */
function initGeolocationManager(options = {}) {
    if (!GeolocationManager.isSupported()) {
        console.error('Geolocation is not supported');
        return null;
    }

    geolocationManager = new GeolocationManager(options);
    return geolocationManager;
}

/**
 * Start location tracking
 */
function startLocationTracking(onUpdate, onError) {
    if (!geolocationManager) {
        console.error('Geolocation manager not initialized');
        return false;
    }

    geolocationManager.startTracking(onUpdate, onError);
    return true;
}

/**
 * Stop location tracking
 */
function stopLocationTracking() {
    if (geolocationManager) {
        geolocationManager.stopTracking();
    }
}

/**
 * Get current position
 */
async function getCurrentPosition() {
    if (!geolocationManager) {
        console.error('Geolocation manager not initialized');
        return null;
    }

    try {
        return await geolocationManager.getCurrentPosition();
    } catch (error) {
        console.error('Failed to get current position:', error);
        return null;
    }
}

/**
 * Get location status
 */
function getLocationStatus() {
    if (!geolocationManager) {
        return { isTracking: false, hasPosition: false };
    }

    return geolocationManager.getLocationStatus();
}

// Export for use in other modules
window.GeolocationManager = GeolocationManager;
window.initGeolocationManager = initGeolocationManager;
window.startLocationTracking = startLocationTracking;
window.stopLocationTracking = stopLocationTracking;
window.getCurrentPosition = getCurrentPosition;
window.getLocationStatus = getLocationStatus;
