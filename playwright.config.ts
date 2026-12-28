/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

const isCI = !!process.env.CI
const forceFastFail = process.env.PLAYWRIGHT_FAST_FAIL === '1'
const isDevelopmentFastFail = forceFastFail || (!isCI && process.env.PLAYWRIGHT_FAST_FAIL !== '0')
// Set PLAYWRIGHT_BASE_URL to run against an existing instance instead of a disposable container.
// The instance needs debug mode, because the specs load the sample PDF from the LibreSign develop route.
const externalServer = process.env.PLAYWRIGHT_BASE_URL
// Test helpers build their own request contexts from this variable.
process.env.PLAYWRIGHT_BASE_URL ??= `http://localhost:${process.env.NEXTCLOUD_PORT ?? '8089'}`
// Address at which Nextcloud reaches itself. Inside the container it listens on port 80, not on the published port.
process.env.PLAYWRIGHT_NEXTCLOUD_SELF_URL ??= externalServer?.replace(/\/$/, '') ?? 'http://localhost'

/**
 * See https://playwright.dev/docs/test-configuration.
 */
export default defineConfig({
	testDir: './playwright/e2e',

	webServer: externalServer
		? undefined
		: {
				command: 'node playwright/start-nextcloud-server.mjs',
				stdout: 'pipe',
				stderr: 'pipe',
				wait: { stdout: /LibreSign Nextcloud container ready for Playwright/ },
				// Container start, app setup and the signing binaries download take a while.
				timeout: 10 * 60 * 1000,
				reuseExistingServer: !isCI,
				gracefulShutdown: { signal: 'SIGTERM', timeout: 30 * 1000 },
			},

	/* Run tests in files in parallel */
	fullyParallel: true,
	/* Fail the build on CI if you accidentally left test.only in the source code. */
	forbidOnly: isCI,
	/* Retry on CI only, unless fast-fail is explicitly forced for local debugging. */
	retries: isDevelopmentFastFail ? 0 : (isCI ? 2 : 0),
	/* Opt out of parallel tests on CI. */
	workers: isCI ? 1 : undefined,
	/* Reporter to use. See https://playwright.dev/docs/test-reporters */
	reporter: isCI ? [['list'], ['github'], ['blob']] : 'list',
	/* Keep CI stable but allow fast-fail debugging locally via PLAYWRIGHT_FAST_FAIL=1. */
	timeout: isDevelopmentFastFail ? 30000 : 60000,

	/* Shared settings for all the projects below. */
	use: {
		/* Base URL to use in actions like `await page.goto('./apps/libresign')`. */
		baseURL: process.env.PLAYWRIGHT_BASE_URL,

		/* Force E2E execution in English regardless of container/user locale. */
		locale: 'en-US',
		extraHTTPHeaders: {
			'Accept-Language': 'en-US,en;q=0.9',
		},

		/* Ignore HTTPS errors on local self-signed certificates */
		ignoreHTTPSErrors: true,

		/* Collect trace when retrying the failed test. */
		trace: 'on-first-retry',

		/* Screenshot on failure */
		screenshot: 'only-on-failure',
	},

	projects: [
		{
			name: 'chromium',
			use: {
				...devices['Desktop Chrome'],
			},
		},
	],
})
