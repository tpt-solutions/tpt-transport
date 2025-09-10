module.exports = {
  // Test environment
  testEnvironment: 'jsdom',

  // Test files location
  testMatch: [
    '<rootDir>/frontend/**/*.test.js',
    '<rootDir>/frontend/**/*.spec.js',
    '<rootDir>/tests/frontend/**/*.test.js',
    '<rootDir>/tests/frontend/**/*.spec.js'
  ],

  // Setup files
  setupFilesAfterEnv: [
    '<rootDir>/tests/frontend/setup.js'
  ],

  // Module name mapping
  moduleNameMapping: {
    '^@/(.*)$': '<rootDir>/frontend/$1',
    '^@core/(.*)$': '<rootDir>/frontend/js/core/$1',
    '^@utils/(.*)$': '<rootDir>/frontend/js/utils/$1',
    '^@components/(.*)$': '<rootDir>/frontend/js/components/$1'
  },

  // File extensions
  moduleFileExtensions: [
    'js',
    'json',
    'vue'
  ],

  // Transform files
  transform: {
    '^.+\\.js$': 'babel-jest',
    '^.+\\.vue$': 'vue-jest'
  },

  // Coverage configuration
  collectCoverageFrom: [
    'frontend/**/*.js',
    '!frontend/**/vendor/**',
    '!frontend/**/*.min.js',
    '!frontend/**/*.config.js'
  ],

  coverageDirectory: 'tests/reports/frontend-coverage',

  coverageReporters: [
    'html',
    'text',
    'lcov',
    'clover'
  ],

  // Coverage thresholds
  coverageThreshold: {
    global: {
      branches: 70,
      functions: 80,
      lines: 80,
      statements: 80
    }
  },

  // Test timeout
  testTimeout: 10000,

  // Verbose output
  verbose: true,

  // Clear mocks between tests
  clearMocks: true,

  // Restore mocks between tests
  restoreMocks: true,

  // Maximum number of workers
  maxWorkers: '50%',

  // Bail on first failure in CI
  bail: process.env.CI === 'true' ? 1 : 0,

  // Global setup and teardown
  globalSetup: '<rootDir>/tests/frontend/global-setup.js',
  globalTeardown: '<rootDir>/tests/frontend/global-teardown.js',

  // Test environment options
  testEnvironmentOptions: {
    url: 'https://jestjs.io/'
  }
};
