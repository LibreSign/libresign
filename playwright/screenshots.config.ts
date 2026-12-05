/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

import baseConfig from '../playwright.config'

const baseURL = process.env.PLAYWRIGHT_BASE_URL ?? 'https://localhost'

/**
 * Whether the hostname can only point to the local machine.
 *
 * @param hostname URL hostname
 */
function isLocalHostname(hostname: string): boolean {
	return hostname === 'localhost'
		|| hostname.endsWith('.localhost')
		|| /^127(\.\d{1,3}){3}$/.test(hostname)
		|| hostname === '[::1]'
}

const isLocalTarget = isLocalHostname(new URL(baseURL).hostname)

// The screenshot generator logs in with administrator credentials.
// Refuse other targets before any request is sent unless if the operator explicitly opts in.
if (!isLocalTarget && process.env.SCREENSHOTS_ALLOW_REMOTE_TARGET !== '1') {
	throw new Error(`Refusing to generate screenshots against ${baseURL}: only local development instances are allowed by default. `
		+ 'Set SCREENSHOTS_ALLOW_REMOTE_TARGET=1 if this is a disposable test instance.')
}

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
	use: {
		...baseConfig.use,
		baseURL,
		// Self-signed certificates are expected only on local instances; any
		// other target must present a valid certificate.
		ignoreHTTPSErrors: isLocalTarget,
	},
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
