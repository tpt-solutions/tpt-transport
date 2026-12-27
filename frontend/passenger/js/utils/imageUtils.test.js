/**
 * @jest-environment jsdom
 */
import {
    supportsWebP,
    loadImageWithFallback,
    lazyLoadImages,
    preloadCriticalImages
} from './imageUtils.js';

// Let the async WebP check settle before asserting on img.src
const flush = () => new Promise(resolve => setTimeout(resolve, 0));

describe('imageUtils', () => {
    const originalBitmap = global.createImageBitmap;
    const originalFetch = global.fetch;
    const originalObserver = global.IntersectionObserver;

    afterEach(() => {
        global.createImageBitmap = originalBitmap;
        global.fetch = originalFetch;
        global.IntersectionObserver = originalObserver;
        document.head.innerHTML = '';
        document.body.innerHTML = '';
    });

    describe('supportsWebP', () => {
        test('returns false when createImageBitmap is unavailable', async () => {
            delete global.createImageBitmap;
            await expect(supportsWebP()).resolves.toBe(false);
        });

        test('returns true when the WebP sample decodes', async () => {
            global.fetch = jest.fn(() => Promise.resolve({ blob: () => Promise.resolve({}) }));
            global.createImageBitmap = jest.fn(() => Promise.resolve({}));
            await expect(supportsWebP()).resolves.toBe(true);
        });

        test('returns false when the WebP sample fails to decode', async () => {
            global.fetch = jest.fn(() => Promise.resolve({ blob: () => Promise.resolve({}) }));
            global.createImageBitmap = jest.fn(() => Promise.reject(new Error('decode failed')));
            await expect(supportsWebP()).resolves.toBe(false);
        });

        test('returns false when fetching the sample throws', async () => {
            global.fetch = jest.fn(() => Promise.reject(new Error('network')));
            global.createImageBitmap = jest.fn(() => Promise.resolve({}));
            await expect(supportsWebP()).resolves.toBe(false);
        });
    });

    describe('loadImageWithFallback', () => {
        test('applies alt, className and loading attributes', () => {
            delete global.createImageBitmap;
            const img = loadImageWithFallback('/img/stop', 'Bus stop', {
                className: 'thumb',
                loading: 'lazy'
            });
            expect(img.alt).toBe('Bus stop');
            expect(img.className).toBe('thumb');
            expect(img.loading).toBe('lazy');
        });

        test('uses the .webp source when WebP is supported', async () => {
            global.fetch = jest.fn(() => Promise.resolve({ blob: () => Promise.resolve({}) }));
            global.createImageBitmap = jest.fn(() => Promise.resolve({}));
            const img = loadImageWithFallback('/img/stop');
            await flush();
            expect(img.getAttribute('src')).toBe('/img/stop.webp');
        });

        test('falls back to the .png source when WebP is not supported', async () => {
            delete global.createImageBitmap;
            const img = loadImageWithFallback('/img/stop');
            await flush();
            expect(img.getAttribute('src')).toBe('/img/stop.png');
        });
    });

    describe('lazyLoadImages', () => {
        test('loads every data-src image immediately without IntersectionObserver', () => {
            delete global.IntersectionObserver;
            document.body.innerHTML = `
                <img id="a" data-src="/a.png">
                <img id="b" data-src="/b.png">
                <img id="c">`;

            lazyLoadImages();

            const a = document.getElementById('a');
            const b = document.getElementById('b');
            expect(a.getAttribute('src')).toBe('/a.png');
            expect(a.hasAttribute('data-src')).toBe(false);
            expect(b.getAttribute('src')).toBe('/b.png');
            expect(document.getElementById('c').hasAttribute('src')).toBe(false);
        });

        test('observes each matching image when IntersectionObserver is available', () => {
            const observe = jest.fn();
            global.IntersectionObserver = jest.fn(() => ({ observe, unobserve: jest.fn() }));
            document.body.innerHTML = '<img data-src="/a.png"><img data-src="/b.png">';

            lazyLoadImages();

            expect(global.IntersectionObserver).toHaveBeenCalledTimes(1);
            expect(observe).toHaveBeenCalledTimes(2);
        });

        test('uses a custom selector', () => {
            delete global.IntersectionObserver;
            document.body.innerHTML = '<img class="lazy" data-src="/x.png"><img data-src="/y.png">';

            lazyLoadImages('img.lazy');

            expect(document.querySelector('img.lazy').getAttribute('src')).toBe('/x.png');
            expect(document.querySelector('img:not(.lazy)').hasAttribute('src')).toBe(false);
        });
    });

    describe('preloadCriticalImages', () => {
        test('appends a preload link for each URL', () => {
            preloadCriticalImages(['/hero.webp', '/logo.png']);

            const links = document.head.querySelectorAll('link[rel="preload"]');
            expect(links).toHaveLength(2);
            expect(links[0].getAttribute('href')).toBe('/hero.webp');
            expect(links[1].getAttribute('href')).toBe('/logo.png');
            expect(links[0].as).toBe('image');
        });

        test('does nothing for an empty list', () => {
            preloadCriticalImages([]);
            expect(document.head.querySelectorAll('link').length).toBe(0);
        });
    });
});
