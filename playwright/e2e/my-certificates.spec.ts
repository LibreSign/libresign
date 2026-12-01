/**
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
*/

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'
import { mkdir } from 'node:fs/promises'
import { resolve } from 'node:path'
import { login } from '../support/nc-login.ts'
import { expandSettingsMenu } from '../support/nc-navigation.ts'

const SCREENSHOT_DIR = resolve(process.cwd(), 'build/playwright/visual-output')

test.describe.configure({ mode: 'serial', timeout: 180000 })

let adminContext: APIRequestContext

test.beforeEach(async () => {
	const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
	const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'
	adminContext = await request.newContext()
	await login(adminContext, adminUser, adminPassword)
})

test.afterEach(async () => {
	await adminContext?.dispose()
})

async function shot(page: Page, name: string): Promise<void> {
	await mkdir(SCREENSHOT_DIR, { recursive: true })
	await page.screenshot({ path: resolve(SCREENSHOT_DIR, `${name}.png`), fullPage: true })
}

test('My certificates page renders with certificate controls', async ({ page }) => {
	test.slow()

	await login(
		page.request,
		process.env.NEXTCLOUD_ADMIN_USER ?? 'admin',
		process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin',
	)

	// Navigate to Settings > My certificates
	await page.goto('./apps/libresign')
	await page.locator('#app-navigation-vue').waitFor({ state: 'visible' })
	await expandSettingsMenu(page)

	// The "My certificates" nav item should be visible in the settings sidebar
	await expect(page.getByRole('link', { name: /My certificates/i })).toBeVisible({ timeout: 20_000 })
	await shot(page, '01-settings-my-certificates-nav')

	// Open the My certificates page
	await page.getByRole('link', { name: /My certificates/i }).click()
	await expect(page.getByRole('heading', { name: /My certificates/i })).toBeVisible({ timeout: 20_000 })
	await shot(page, '02-my-certificates-page')

	// Certificate controls should be present (upload/create/read/delete/password)
	await expect(page.getByText(/Upload, create, read, delete or change the password/i)).toBeVisible()
	await shot(page, '03-my-certificates-controls')

	// Navigate back to Account - the certificate block is gone from the page content
	await page.getByRole('link', { name: /Account/i }).click()
	await expect(page.getByRole('heading', { name: /Details/i })).toBeVisible({ timeout: 20_000 })
	await expect(page.getByRole('main').getByText(/certificate/i)).toHaveCount(0)
	await shot(page, '04-account-no-certificate-block')
})
