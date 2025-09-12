/**
 * Image Utility Functions
 * Handles WebP image format with fallbacks and lazy loading
 */

/**
 * Check if browser supports WebP format
 * @returns {Promise<boolean>} Promise that resolves to true if WebP is supported
 */
export async function supportsWebP() {
    if (!self.createImageBitmap) return false;
    
    const webpData = 'data:image/webp;base64,UklGRh4AAABXRUJQVlA4TBEAAAAvAAAAAAfQ//73v/+BiOh/AAA=';
    try {
        const blob = await fetch(webpData).then(r => r.blob());
        return await createImageBitmap(blob).then(() => true, () => false);
    } catch (err) {
        return false;
    }
}

/**
 * Load an image with WebP fallback
 * @param {string} src - Base image source (without extension)
 * @param {string} alt - Alt text for the image
 * @param {object} options - Additional options (className, loading, etc.)
 * @returns {HTMLImageElement} Image element
 */
export function loadImageWithFallback(src, alt = '', options = {}) {
    const img = new Image();
    
    // Set common attributes
    img.alt = alt;
    if (options.className) img.className = options.className;
    if (options.loading) img.loading = options.loading; // 'lazy' or 'eager'
    
    // Check WebP support and set appropriate source
    supportsWebP().then(supported => {
        if (supported) {
            img.src = `${src}.webp`;
        } else {
            // Fallback to original format based on file type
            img.src = `${src}.png`; // or .jpg depending on your setup
        }
    });
    
    return img;
}

/**
 * Lazy load images with Intersection Observer
 * @param {string} selector - CSS selector for images to lazy load
 */
export function lazyLoadImages(selector = 'img[data-src]') {
    // Check if Intersection Observer is supported
    if (!('IntersectionObserver' in window)) {
        // Fallback: load all images immediately
        document.querySelectorAll(selector).forEach(img => {
            if (img.dataset.src) {
                img.src = img.dataset.src;
                img.removeAttribute('data-src');
            }
        });
        return;
    }
    
    // Create Intersection Observer
    const imageObserver = new IntersectionObserver((entries, observer) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                const img = entry.target;
                
                // Load the image
                if (img.dataset.src) {
                    img.src = img.dataset.src;
                    img.removeAttribute('data-src');
                }
                
                // Stop observing this image
                observer.unobserve(img);
            }
        });
    });
    
    // Observe all images with data-src attribute
    document.querySelectorAll(selector).forEach(img => {
        imageObserver.observe(img);
    });
}

/**
 * Preload critical images
 * @param {string[]} imageUrls - Array of image URLs to preload
 */
export function preloadCriticalImages(imageUrls) {
    imageUrls.forEach(url => {
        const link = document.createElement('link');
        link.rel = 'preload';
        link.as = 'image';
        link.href = url;
        document.head.appendChild(link);
    });
}

/**
 * Convert image to WebP format (for modern browsers)
 * @param {HTMLImageElement} img - Image element to convert
 * @param {number} quality - Quality level (0-100)
 * @returns {Promise<string>} Promise that resolves to WebP data URL
 */
export function convertToWebP(img, quality = 80) {
    return new Promise((resolve, reject) => {
        const canvas = document.createElement('canvas');
        const ctx = canvas.getContext('2d');
        
        canvas.width = img.width;
        canvas.height = img.height;
        
        ctx.drawImage(img, 0, 0);
        
        try {
            const dataUrl = canvas.toDataURL('image/webp', quality / 100);
            resolve(dataUrl);
        } catch (error) {
            reject(error);
        }
    });
}

// Export all functions as default
export default {
    supportsWebP,
    loadImageWithFallback,
    lazyLoadImages,
    preloadCriticalImages,
    convertToWebP
};