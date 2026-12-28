/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'

import { expect, test } from '@playwright/test'
import { ensureCatalogSettingCardVisible } from '../support/footer-policy-workbench.ts'
import { login } from '../support/nc-login.ts'
import {
	deleteAppConfig,
	deleteGroup,
	deleteUser,
	ensureGroupExists,
	ensureOpenSslRootCertificate,
	ensureSubadminOfGroup,
	ensureUserExists,
	ensureUserInGroup,
	getAppConfig,
	setAppConfig,
	setUserLanguage,
} from '../support/nc-provisioning.ts'
import {
	createAuthenticatedRequestContext,
	getSystemPolicySnapshot,
	restoreSystemPolicySnapshot,
	setSystemPolicyEntry,
} from '../support/policy-api.ts'
import { openPolicyWorkbenchSystemRuleEditor, waitForPolicyWorkbenchIdle } from '../support/policy-workbench-rules.ts'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'
const integrationsPath = './ocs/v2.php/apps/libresign/api/v1/admin/signing/integrations'
const driversPath = './ocs/v2.php/apps/libresign/api/v1/admin/signing/drivers'
const runId = Date.now().toString(36)
const productionName = `E2E production ${runId}`
const homologationName = `E2E homologation ${runId}`
const accessToken = `e2e-synthetic-token-${runId}`
const groupId = `e2e-external-signing-${runId}`
const groupAdminUser = `e2e-external-signing-admin-${runId}`
const groupAdminPassword = '123456'

type IntegrationSummary = { id: string, name: string, revision: number }

test.describe.configure({ mode: 'serial', retries: 0, timeout: 120000 })

let adminRequest: APIRequestContext
let originalExperimentalFeatures: string | null
let originalExternalSigningPolicy: SystemPolicySnapshot | undefined

async function listIntegrations(): Promise<IntegrationSummary[]> {
	const integrations: IntegrationSummary[] = []
	let cursor = 0
	for (;;) {
		const response = await adminRequest.get(integrationsPath, { params: { afterId: cursor, pageSize: 200 } })
		expect(response.status(), 'listing external signing integrations').toBe(200)
		const page = (await response.json()).ocs.data as { items: IntegrationSummary[], nextCursor: number | null }
		integrations.push(...page.items)
		if (page.nextCursor === null) {
			return integrations
		}
		cursor = page.nextCursor
	}
}

async function removeIntegrationsCreatedByThisRun(): Promise<void> {
	for (const integration of await listIntegrations()) {
		if (integration.name.endsWith(runId)) {
			const deletion = await adminRequest.delete(`${integrationsPath}/${integration.id}`, { params: { revision: integration.revision } })
			expect(deletion.status(), `removing ${integration.name}`).toBe(200)
		}
	}
}

async function openSignatureServicesDialog(page: Page): Promise<Locator> {
	await page.goto('./settings/admin/libresign', { waitUntil: 'domcontentloaded' })
	await waitForPolicyWorkbenchIdle(page)
	const card = await ensureCatalogSettingCardVisible(page, /Signing with a digital certificate/i, 'digital certificate')
	await card.click()
	const policyDialog = page.getByRole('dialog').filter({ hasText: /Signing with a digital certificate/i }).first()
	await expect(policyDialog).toBeVisible({ timeout: 10000 })
	await page.getByText(/Loading rules/i).waitFor({ state: 'hidden', timeout: 20000 }).catch(() => {})

	const ruleDialog = await openPolicyWorkbenchSystemRuleEditor(policyDialog)
	await ruleDialog.getByRole('button', { name: 'Manage signing services' }).click()
	const servicesDialog = page.getByRole('dialog', { name: 'Digital signature services' })
	await expect(servicesDialog).toBeVisible({ timeout: 10000 })
	await expect(servicesDialog.getByText('Loading signing services…')).toBeHidden({ timeout: 20000 })
	return servicesDialog
}

async function addService(page: Page, servicesDialog: Locator, name: string, token?: string): Promise<void> {
	await servicesDialog.getByRole('button', { name: 'Add signing service' }).click()
	await servicesDialog.getByLabel('Name shown to signers').fill(name)
	await servicesDialog.getByLabel('CSC service URL').fill('https://csc.example.org')
	if (token) {
		await servicesDialog.getByLabel('CSC service access token').fill(token)
	}
	const [response] = await Promise.all([
		page.waitForResponse((response) => response.request().method() === 'POST'
			&& response.url().includes('/apps/libresign/api/v1/admin/signing/integrations')),
		servicesDialog.getByRole('button', { name: 'Save', exact: true }).click(),
	])
	expect(response.status()).toBe(201)
	await expect(servicesDialog.getByText(name, { exact: true })).toBeVisible()
}

async function chooseAction(page: Page, servicesDialog: Locator, name: string, action: string): Promise<void> {
	await servicesDialog.getByRole('button', { name: `Actions for ${name}` }).click()
	await page.getByRole('menuitem', { name: action }).click()
}

test.beforeAll(async () => {
	adminRequest = await createAuthenticatedRequestContext(adminUser, adminPassword)
	originalExperimentalFeatures = await getAppConfig(adminRequest, 'libresign', 'experimental_features')
	originalExternalSigningPolicy = await getSystemPolicySnapshot(adminRequest, 'external_signing_enabled')
})

test.afterAll(async () => {
	if (originalExternalSigningPolicy === undefined) {
		await adminRequest?.dispose()
		return
	}
	try {
		await setAppConfig(adminRequest, 'libresign', 'experimental_features', '1')
		await removeIntegrationsCreatedByThisRun()
	} finally {
		try {
			await restoreSystemPolicySnapshot(adminRequest, 'external_signing_enabled', originalExternalSigningPolicy)
		} finally {
			await deleteUser(adminRequest, groupAdminUser, adminUser, adminPassword).catch(() => {})
			await deleteGroup(adminRequest, groupId, adminUser, adminPassword).catch(() => {})
			if (originalExperimentalFeatures === null || originalExperimentalFeatures === '') {
				await deleteAppConfig(adminRequest, 'libresign', 'experimental_features')
			} else {
				await setAppConfig(adminRequest, 'libresign', 'experimental_features', originalExperimentalFeatures)
			}
			await adminRequest.dispose()
		}
	}
})

test('external signing administration stays hidden while experimental features are off', async ({ page }) => {
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '0')
	await login(page.request, adminUser, adminPassword)

	expect((await adminRequest.get(driversPath)).status()).toBe(404)
	expect((await adminRequest.get(integrationsPath)).status()).toBe(404)

	await page.goto('./settings/admin/libresign', { waitUntil: 'domcontentloaded' })
	await waitForPolicyWorkbenchIdle(page)
	await page.getByRole('textbox', { name: /Search settings/i }).first().fill('digital certificate')
	await expect(page.getByRole('button', { name: /Signing with a digital certificate/i })).toHaveCount(0)
})

test('administrator manages two instance-wide CSC services without the saved token reappearing', async ({ page }) => {
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '1')
	await login(page.request, adminUser, adminPassword)

	const servicesDialog = await openSignatureServicesDialog(page)
	await addService(page, servicesDialog, productionName, accessToken)
	await addService(page, servicesDialog, homologationName)

	const created = (await listIntegrations()).filter((integration) => integration.name.endsWith(runId))
	expect(created.map((integration) => integration.name).sort()).toEqual([homologationName, productionName].sort())
	const production = created.find((integration) => integration.name === productionName)!
	const detailResponse = await adminRequest.get(`${integrationsPath}/${production.id}`)
	expect(await detailResponse.text()).not.toContain(accessToken)
	expect((await detailResponse.json()).ocs.data.secretFields).toEqual([{ key: 'accessToken', isConfigured: true }])

	await chooseAction(page, servicesDialog, productionName, 'Edit')
	await expect(servicesDialog.getByText('Access information is already saved.', { exact: false })).toBeVisible()
	await expect(servicesDialog.getByLabel('CSC service access token')).toHaveValue('')
	expect(await page.content()).not.toContain(accessToken)
	await servicesDialog.getByRole('button', { name: 'Cancel' }).click()

	await chooseAction(page, servicesDialog, homologationName, 'Remove')
	const [deletion] = await Promise.all([
		page.waitForResponse((response) => response.request().method() === 'DELETE'
			&& response.url().includes('/apps/libresign/api/v1/admin/signing/integrations/')),
		servicesDialog.getByRole('button', { name: 'Remove service' }).click(),
	])
	expect(deletion.status()).toBe(200)
	await expect(servicesDialog.getByText(homologationName, { exact: true })).toHaveCount(0)
	await expect(servicesDialog.getByText(productionName, { exact: true })).toBeVisible()
})

test('group administrator sees the delegated policy without querying the administrator driver catalog', async ({ page }) => {
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '1')
	await ensureOpenSslRootCertificate(adminRequest, 'LibreSign Test')
	await ensureUserExists(adminRequest, groupAdminUser, groupAdminPassword)
	await ensureGroupExists(adminRequest, groupId)
	await ensureUserInGroup(adminRequest, groupAdminUser, groupId)
	await ensureSubadminOfGroup(adminRequest, groupAdminUser, groupId)
	await setUserLanguage(adminRequest, groupAdminUser, 'en')
	await setSystemPolicyEntry(adminRequest, 'external_signing_enabled', JSON.stringify(false), true)

	const driverRequests: string[] = []
	page.on('request', (request) => {
		if (request.url().includes('/apps/libresign/api/v1/admin/signing/drivers')) {
			driverRequests.push(request.url())
		}
	})
	await login(page.request, groupAdminUser, groupAdminPassword)
	await page.goto('./apps/libresign/f/policies', { waitUntil: 'domcontentloaded' })
	await waitForPolicyWorkbenchIdle(page)

	await expect(await ensureCatalogSettingCardVisible(page, /Signing with a digital certificate/i, 'digital certificate')).toBeVisible()
	expect(driverRequests).toEqual([])
})
