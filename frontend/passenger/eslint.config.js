// ESLint flat config (ESLint 9+). Replaces the legacy "eslintConfig" block in package.json,
// which ESLint 9 ignores. Uses ESLint's recommended rule set and keeps the project's own rules.
const js = require('@eslint/js');

const browserGlobals = {
  window: 'readonly',
  document: 'readonly',
  navigator: 'readonly',
  localStorage: 'readonly',
  sessionStorage: 'readonly',
  fetch: 'readonly',
  WebSocket: 'readonly',
  console: 'readonly',
  setTimeout: 'readonly',
  clearTimeout: 'readonly',
  setInterval: 'readonly',
  clearInterval: 'readonly',
  URLSearchParams: 'readonly',
  Promise: 'readonly',
  performance: 'readonly',
  gtag: 'readonly',
  location: 'readonly',
  MutationObserver: 'readonly',
  Node: 'readonly',
  screen: 'readonly',
  TextEncoder: 'readonly',
  crypto: 'readonly',
  define: 'readonly',
  Notification: 'readonly',
  PerformanceObserver: 'readonly',
  IntersectionObserver: 'readonly',
  caches: 'readonly',
  indexedDB: 'readonly',
  CustomEvent: 'readonly',
  self: 'readonly',
  createImageBitmap: 'readonly',
  Image: 'readonly',
  global: 'readonly',
  require: 'readonly',
  // App globals shared between scripts
  TPTApp: 'readonly',
  apiClient: 'readonly',
  NotificationManager: 'readonly',
  initNotificationManager: 'readonly',
  Workbox: 'readonly',
};

const jestGlobals = {
  describe: 'readonly',
  test: 'readonly',
  it: 'readonly',
  expect: 'readonly',
  beforeEach: 'readonly',
  afterEach: 'readonly',
  beforeAll: 'readonly',
  afterAll: 'readonly',
  jest: 'readonly',
};

module.exports = [
  {
    ignores: ['dist/**', 'node_modules/**', 'coverage/**'],
  },
  {
    files: ['js/**/*.js', '*.js'],
    languageOptions: {
      ecmaVersion: 2021,
      sourceType: 'module',
      globals: { ...browserGlobals, module: 'writable' },
    },
    rules: {
      ...js.configs.recommended.rules,
      'no-console': 'warn',
      'no-debugger': 'warn',
      'no-unused-vars': 'warn',
      'prefer-const': 'error',
      'no-var': 'error',
    },
  },
  {
    files: ['js/**/*.test.js'],
    languageOptions: {
      globals: { ...browserGlobals, ...jestGlobals },
    },
  },
];
