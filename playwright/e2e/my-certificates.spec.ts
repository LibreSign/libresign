/**
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
*/

import { mkdir } from 'node:fs/promises'
import { resolve } from 'node:path'

import { expect, request, test, type APIRequestContext, type Page } from '@playwright/test'

import { login } from '../support/nc-login'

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
	await expect(page.getByRole('link', { name: /Settings/i })).toBeVisible({ timeout: 20_000 })
	await page.getByRole('link', { name: /Settings/i }).click()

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

	// Navigate back to Account - certificate block should be gone
	await page.getByRole('link', { name: /Account/i }).click()
	await expect(page.getByRole('heading', { name: /Details/i })).toBeVisible({ timeout: 20_000 })
	await expect(page.getByText(/Certificate/i, { useInnerText: true })).not.toBeVisible()
	await shot(page, '04-account-no-certificate-block')
})

test('My certificates nav item is hidden on public signing pages', async ({ page }) => {
	test.slow()

	// Public signing page - no authentication
	await page.goto('./apps/libresign/p/sign/test-uuid/pdf')
	await expect(page.getByRole('link', { name: /Settings/i })).not.toBeVisible()
	await shot(page, '05-public-signing-no-settings')
})
