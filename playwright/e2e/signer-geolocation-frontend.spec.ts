/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'

import { login } from '../support/nc-login.ts'
import {
	createAuthenticatedRequestContext,
	getEffectivePolicy,
	getSystemPolicySnapshot,
	policyRequest,
	restoreSystemPolicySnapshot,
	setSystemPolicyEntry,
} from '../support/policy-api.ts'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'
import type { Page } from '@playwright/test'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

const DEVICE_POLICY = 'signer_device_geolocation'
const IP_POLICY = 'signer_ip_geolocation'

let adminContext: Awaited<ReturnType<typeof createAuthenticatedRequestContext>> | null = null
let originalDevice: SystemPolicySnapshot | null = null
let originalIp: SystemPolicySnapshot | null = null
let originalGeoIpPath: string | null = null

test.describe.configure({ mode: 'serial', retries: 0, timeout: 90000 })

test.afterEach(async () => {
	if (!adminContext) {
		return
	}

	if (originalDevice) {
		await restoreSystemPolicySnapshot(adminContext, DEVICE_POLICY, originalDevice)
	}
	if (originalIp) {
		await restoreSystemPolicySnapshot(adminContext, IP_POLICY, originalIp)
	}
	if (originalGeoIpPath !== null) {
		await policyRequest(adminContext, 'POST', '/apps/libresign/api/v1/admin/geoip', {
			path: originalGeoIpPath,
		})
	}
	await adminContext.dispose()
	adminContext = null
	originalDevice = null
	originalIp = null
	originalGeoIpPath = null
})

async function openGeolocationCategory(page: Page) {
	const section = page.locator('[data-category-key="signer-geolocation"]')
	const toggle = section.locator('.policy-workbench__category-toggle')
	await expect(toggle).toHaveAttribute('aria-expanded', /^(true|false)$/)
	if (await toggle.getAttribute('aria-expanded') === 'false') {
		await toggle.click()
	}
	await expect(toggle).toHaveAttribute('aria-expanded', 'true')
	return section
}

test('Policy Workbench groups device and IP geolocation as independent cards', async ({ page }) => {
	adminContext = await createAuthenticatedRequestContext(adminUser, adminPassword)
	originalDevice = await getSystemPolicySnapshot(adminContext, DEVICE_POLICY)
	originalIp = await getSystemPolicySnapshot(adminContext, IP_POLICY)

	await setSystemPolicyEntry(adminContext, DEVICE_POLICY, JSON.stringify({ mode: 'optional' }), true)
	await setSystemPolicyEntry(adminContext, IP_POLICY, JSON.stringify({ mode: 'enabled' }), true)

	const device = await getEffectivePolicy(adminContext, DEVICE_POLICY)
	const ip = await getEffectivePolicy(adminContext, IP_POLICY)
	expect(device?.effectiveValue).toEqual({ mode: 'optional' })
	expect(ip?.effectiveValue).toEqual({ mode: 'enabled' })

	await login(page.request, adminUser, adminPassword)
	await page.goto('./settings/admin/libresign')

	const geolocationSection = await openGeolocationCategory(page)
	await expect(geolocationSection.getByText('Signer geolocation', { exact: true })).toBeVisible()
	await expect(geolocationSection.getByRole('heading', { name: 'Device-reported location' })).toBeVisible()
	await expect(geolocationSection.getByRole('heading', { name: 'IP-based approximate location' })).toBeVisible()
	await expect(page.getByRole('heading', { name: 'GeoIP database' })).toHaveCount(0)
})

async function openIpGeolocationSettingDialog(page: Page) {
	const geolocationSection = await openGeolocationCategory(page)
	const ipCard = geolocationSection.locator('article').filter({
		has: page.getByRole('heading', { name: 'IP-based approximate location' }),
	})
	await ipCard.getByRole('button', { name: 'Configure setting' }).click()

	const settingDialog = page.getByRole('dialog', { name: 'IP-based approximate location' })
	await expect(settingDialog).toBeVisible()
	await expect(settingDialog.locator('[data-cy="geoip-database-dependency"]')).toBeVisible()
	await expect(settingDialog.getByText(/GeoIP database:/)).toBeVisible()
	await expect(settingDialog.getByRole('button', { name: 'Configure' })).toBeVisible()
	return settingDialog
}

test('GeoIP admin settings save, replace, and clear a path without exposing signer data', async ({ page }) => {
	adminContext = await createAuthenticatedRequestContext(adminUser, adminPassword)

	const original = await policyRequest(adminContext, 'GET', '/apps/libresign/api/v1/admin/geoip')
	expect(original.httpStatus).toBe(200)
	originalGeoIpPath = typeof original.data.path === 'string' ? original.data.path : ''

	await login(page.request, adminUser, adminPassword)
	await page.goto('./settings/admin/libresign')

	const settingDialog = await openIpGeolocationSettingDialog(page)
	await settingDialog.getByRole('button', { name: 'Configure' }).click()

	const geoIpDialog = page.getByRole('dialog', { name: 'GeoIP database' })
	await expect(geoIpDialog).toBeVisible()
	const geoIpForm = geoIpDialog.locator('[data-cy="geoip-database-form"]')
	await expect(geoIpForm).toBeVisible()
	const pathInput = geoIpDialog.getByLabel('Database path')
	await expect(pathInput).toBeVisible()
	await expect(geoIpDialog.getByText('Status:')).toBeVisible()
	await pathInput.fill('/tmp/libresign-missing-geoip.mmdb')
	await geoIpDialog.getByRole('button', { name: 'Save', exact: true }).click()
	// Status appears both as the NoteCard heading and the Status: dd value.
	await expect(geoIpDialog.getByRole('strong').filter({ hasText: 'Not found' })).toBeVisible()
	await expect(geoIpDialog.getByText('This does not prevent signatures')).toBeVisible()
	await expect(geoIpDialog).not.toContainText('sourceIp')

	await geoIpDialog.getByRole('button', { name: 'Clear path' }).click()
	await expect(pathInput).toHaveValue('')
})
