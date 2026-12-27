// ESLint flat config (ESLint 9+). Replaces the legacy "eslintConfig" block in package.json,
// which ESLint 9 ignores. Reuses the airbnb-base rule set and keeps the project's own rules.
const airbnb = require('eslint-config-airbnb-base');
const importPlugin = require('eslint-plugin-import');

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
  // App globals shared between scripts
  TPTApp: 'readonly',
  apiClient: 'readonly',
  NotificationManager: 'readonly',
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
    plugins: { import: importPlugin },
    settings: {
      'import/resolver': { node: { extensions: ['.js', '.json'] } },
    },
    rules: {
      ...airbnb.rules,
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
