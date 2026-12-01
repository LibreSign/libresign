/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

import baseConfig from '../playwright.config'

/**
 * Playwright configuration used only to regenerate the documentation
 * screenshots. Run it with `npm run screenshots:refresh`.
 */
export default defineConfig({
	...baseConfig,
	testDir: './screenshots',
	fullyParallel: false,
	workers: 1,
	retries: 0,
	timeout: 120_000,
	projects: [
		{
			name: 'chromium',
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1280, height: 768 },
				deviceScaleFactor: 1,
				launchOptions: {
					// Partial raster repaints only invalidated regions on top of
					// existing tiles, which makes anti-aliased edges over blurred
					// backgrounds vary between runs.
					args: ['--disable-partial-raster'],
				},
			},
		},
	],
})
