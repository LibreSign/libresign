/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randomBytes } from 'node:crypto'
import { expect, test } from '@playwright/test'
import { ensureCatalogSettingCardVisible } from '../support/footer-policy-workbench.ts'
import { login } from '../support/nc-login.ts'
import { deleteGroup, deleteUser, ensureGroupExists, ensureSubadminOfGroup, ensureUserExists, ensureUserInGroup } from '../support/nc-provisioning.ts'
import { createAuthenticatedRequestContext, getEffectivePolicy, getSystemPolicySnapshot, policyRequest, restoreSystemPolicySnapshot, setSystemPolicyEntry } from '../support/policy-api.ts'
import { waitForPolicyWorkbenchIdle } from '../support/policy-workbench-rules.ts'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'
const key = 'draw_ink_color'

test('instance ink color is saved, used by signers, and reset independently of stamp rules', async ({ page }) => {
	const admin = await createAuthenticatedRequestContext(adminUser, adminPassword)
	const original = await getSystemPolicySnapshot(admin, key)
	const userId = 'pw_ink_' + randomBytes(8).toString('hex')
	const groupId = userId
	const password = randomBytes(24).toString('base64url')
	const user = await createAuthenticatedRequestContext(userId, password)

	let groupProvisioningStarted = false
	let userProvisioningStarted = false

	try {
		await login(page.request, adminUser, adminPassword)
		groupProvisioningStarted = true
		await ensureGroupExists(page.request, groupId)
		userProvisioningStarted = true
		await ensureUserExists(page.request, userId, password)
		await ensureUserInGroup(page.request, userId, groupId)
		await setSystemPolicyEntry(admin, key, null, false)

		await page.goto('./settings/admin/libresign')
		await waitForPolicyWorkbenchIdle(page)
		const card = await ensureCatalogSettingCardVisible(page, /Signature appearance/i, 'appearance')
		await card.click()
		const setting = page.locator('[data-cy="draw-ink-settings"]')
		await expect(setting).toBeVisible()
		await expect(setting.locator('code')).toHaveText('#000000')
		await setting.getByRole('button', { name: 'Choose color', exact: true }).click()
		const picker = page.locator('.color-picker')
		await picker.locator('label').filter({
			has: page.getByRole('radio', { name: 'Nextcloud blue', exact: true }),
		}).click()
		await picker.getByRole('button', { name: 'Choose', exact: true }).click()
		await expect(setting.locator('code')).toHaveText('#0082c9')
		await setting.getByRole('button', { name: 'Save ink color' }).click()
		await expect.poll(async () => (await getEffectivePolicy(admin, key))?.effectiveValue).toBe('#0082c9')

		await page.reload()
		await waitForPolicyWorkbenchIdle(page)
		await (await ensureCatalogSettingCardVisible(page, /Signature appearance/i, 'appearance')).click()
		await expect(setting.locator('code')).toHaveText('#0082c9')

		const capabilities = await policyRequest(user, 'GET', '/cloud/capabilities')
		expect(capabilities.httpStatus).toBe(200)
		expect(capabilities.data).toMatchObject({
			capabilities: {
				libresign: { config: { 'sign-elements': { 'draw-ink-color': '#0082c9' } } },
			},
		})
		const systemPath = '/apps/libresign/api/v1/policies/system/' + key
		const invalid = await policyRequest(admin, 'POST', systemPath, { value: ['#ff0000'] })
		expect(invalid.httpStatus).toBe(400)
		expect((await policyRequest(user, 'POST', systemPath, { value: '#ff0000' })).httpStatus).toBe(403)
		expect((await policyRequest(user, 'PUT', '/apps/libresign/api/v1/policies/user/' + key, { value: '#ff0000' })).httpStatus).toBe(400)

		await ensureSubadminOfGroup(page.request, userId, groupId)
		expect((await policyRequest(user, 'POST', systemPath, { value: '#ff0000' })).httpStatus).toBe(403)
		expect((await getEffectivePolicy(admin, key))?.effectiveValue).toBe('#0082c9')

		await setting.getByRole('button', { name: 'Reset ink color' }).click()
		await expect.poll(async () => (await getEffectivePolicy(admin, key))?.effectiveValue).toBe('#000000')
		await expect(setting.locator('code')).toHaveText('#000000')
		expect((await getSystemPolicySnapshot(admin, key)).exists).toBe(false)
	} finally {
		try {
			await restoreSystemPolicySnapshot(admin, key, original)
		} finally {
			try {
				try {
					if (userProvisioningStarted) {
						await deleteUser(admin, userId, adminUser, adminPassword)
					}
				} finally {
					if (groupProvisioningStarted) {
						await deleteGroup(admin, groupId, adminUser, adminPassword)
					}
				}
			} finally {
				await Promise.all([user.dispose(), admin.dispose()])
			}
		}
	}
})

test('temporary group cleanup accepts an absent group', async ({ request }) => {
	const groupId = 'pw_ink_missing_' + randomBytes(8).toString('hex')
	await deleteGroup(request, groupId, adminUser, adminPassword)
})
