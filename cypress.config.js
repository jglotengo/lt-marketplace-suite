const { defineConfig } = require('cypress');

module.exports = defineConfig({
    e2e: {
        baseUrl: process.env.WP_BASE_URL || 'http://localhost:8080',
        specPattern: 'tests/e2e/**/*.spec.js',
        supportFile: false,
        video: false,
        screenshotsFolder: 'tests/e2e/artifacts/screenshots',
        videosFolder: 'tests/e2e/artifacts/videos',
        downloadsFolder: 'tests/e2e/artifacts/downloads',
        fixturesFolder: 'tests/e2e/fixtures',
        expose: {
            WP_BASE_URL: process.env.WP_BASE_URL || 'http://localhost:8080',
        },
        viewportWidth: 1366,
        viewportHeight: 900,
        defaultCommandTimeout: 10000,
        pageLoadTimeout: 60000,
        retries: {
            runMode: 1,
            openMode: 0,
        },
    },
});
