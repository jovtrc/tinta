/**
 * E2E tests on WordPress Playground: the `@wordpress/scripts` Playwright config,
 * with Playground (`pnpm playground`) as the web server instead of wp-env,
 * in Chrome, Firefox and Safari's engine (`--project=chromium` runs one).
 *
 * The URL is set, not defaulted: `wp-scripts test-playwright` sets WP_BASE_URL
 * from .wp-env.json, which would run the tests (and their cleanup) on the dev site.
 *
 * Fully parallel so `--shard` splits the tests one by one, not file by file;
 * the base config's single worker still runs them one at a time.
 */
process.env.WP_BASE_URL = 'http://127.0.0.1:9400';

const { defineConfig, devices } = require( '@playwright/test' );
const baseConfig = require( '@wordpress/scripts/config/playwright.config.js' );

module.exports = defineConfig( {
	...baseConfig,
	testDir: './tests/e2e',
	fullyParallel: true,
	// Playground runs about 2.5 times slower on CI runners than on a laptop.
	expect: { timeout: process.env.CI ? 30_000 : 5_000 },
	use: {
		...baseConfig.use,
		actionTimeout: process.env.CI ? 20_000 : 10_000,
	},
	webServer: {
		...baseConfig.webServer,
		command: 'pnpm playground',
		port: 9400,
		reuseExistingServer: ! process.env.CI,
	},
	projects: [
		{ name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } },
		{ name: 'firefox', use: { ...devices[ 'Desktop Firefox' ] } },
		{ name: 'webkit', use: { ...devices[ 'Desktop Safari' ] } },
	],
} );
