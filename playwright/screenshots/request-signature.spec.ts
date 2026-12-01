/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerates img/screenshot/request-signature.png.
 *
 * Usage: npm run screenshots:refresh
 *
 * Environment variables (same as the E2E suite):
 * - PLAYWRIGHT_BASE_URL: Nextcloud URL, defaults to https://localhost
 * - NEXTCLOUD_ADMIN_USER / NEXTCLOUD_ADMIN_PASSWORD: account used for the
 *   screenshot, defaults to admin/admin
 *
 * The generator does not change any policy or theming setting, so the result
 * reflects the current state of the target Nextcloud instance. Only the page
 * font is pinned to the Noto Sans files shipped by Nextcloud, so the image does
 * not depend on the fonts installed on the machine running the browser.
 */

import path from 'node:path'

import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

import { login } from '../support/nc-login'
import { expandSettingsMenu } from '../support/nc-navigation'

const screenshotPath = path.resolve(process.cwd(), 'img/screenshot/request-signature.png')

/**
 * Use the Noto Sans files served by Nextcloud instead of the system-ui font
 * resolved by the browser host.
 *
 * @param page Page showing the Nextcloud interface
 * @param baseURL Nextcloud base URL
 */
async function useNextcloudNotoSans(page: Page, baseURL: string): Promise<void> {
	const fontUrl = (file: string) => new URL(`core/fonts/${file}`, baseURL.endsWith('/') ? baseURL : `${baseURL}/`).href
	await page.addStyleTag({
		content: `
			@font-face { font-family: 'Noto Sans'; font-weight: 400; src: url('${fontUrl('NotoSans-Regular-latin.woff2')}') format('woff2'); }
			@font-face { font-family: 'Noto Sans'; font-weight: 700; src: url('${fontUrl('NotoSans-Bold-latin.woff2')}') format('woff2'); }
			* { --font-face: 'Noto Sans', sans-serif !important; }
		`,
	})
	await page.evaluate(() => Promise.all([
		document.fonts.load('400 16px "Noto Sans"'),
		document.fonts.load('700 16px "Noto Sans"'),
	]))
}

test('request signature screenshot', async ({ page, baseURL }) => {
	const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
	const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

	await login(page.request, adminUser, adminPassword)
	// Same heartbeat the web interface sends on user activity. Without it, an
	// expired automatic status hides the avatar badge until the user interacts.
	await page.request.put('./ocs/v2.php/apps/user_status/api/v1/heartbeat', {
		headers: { 'OCS-APIRequest': 'true' },
		form: { status: 'online' },
		failOnStatusCode: true,
	})
	await page.goto('./apps/libresign')

	await expect(page.getByRole('heading', { name: 'Request Signatures' })).toBeVisible()
	await expect(page.getByRole('button', { name: 'Upload from URL' })).toBeVisible()
	await expect(page.getByRole('button', { name: 'Choose from Files' })).toBeVisible()
	await expect(page.getByRole('button', { name: 'Upload', exact: true })).toBeVisible()

	await expandSettingsMenu(page)
	await expect(page.locator('#app-navigation-vue').getByRole('link', { name: 'Account' })).toBeVisible()

	// The status badge is rendered asynchronously; wait for it to keep the
	// header identical between runs.
	await expect(page.locator('#user-menu').getByRole('img', { name: /^User status:/ })).toBeVisible()
	await useNextcloudNotoSans(page, baseURL ?? 'https://localhost')
	await page.waitForFunction(() => Array.from(document.images).every((image) => image.complete))
	await page.evaluate(() => document.fonts.ready)
	await page.mouse.move(0, 0)

	await page.screenshot({
		path: screenshotPath,
		animations: 'disabled',
		caret: 'hide',
	})
})
