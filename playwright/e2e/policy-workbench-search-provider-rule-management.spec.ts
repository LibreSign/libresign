/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { ensureCatalogSettingCardVisible } from '../support/footer-policy-workbench.ts'
import { login } from '../support/nc-login.ts'
import {
	createAuthenticatedRequestContext,
	getSystemPolicySnapshot,
	restoreSystemPolicySnapshot,
	setSystemPolicyEntry,
} from '../support/policy-api.ts'
import {
	openEveryoneRuleFromRowAction,
	waitForPolicyWorkbenchIdle,
} from '../support/policy-workbench-rules.ts'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

const policyKey = 'search_provider_enabled'
const switchLabel = /Show LibreSign documents in search results/i

test.describe.configure({ mode: 'serial', retries: 0, timeout: 120000 })

async function openExistingRule(page: Page): Promise<Locator> {
	await page.goto('./settings/admin/libresign', { waitUntil: 'domcontentloaded' })
	await waitForPolicyWorkbenchIdle(page)

	const card = await ensureCatalogSettingCardVisible(page, /LibreSign search results/i, 'search results')
	await card.click()

	const dialog = page.getByRole('dialog').filter({ hasText: /LibreSign search results/i }).first()
	await expect(dialog).toBeVisible({ timeout: 10000 })
	await openEveryoneRuleFromRowAction(dialog)

	const ruleDialog = page.getByRole('dialog', { name: /Edit rule/i }).last()
	await expect(ruleDialog).toBeVisible({ timeout: 10000 })
	return ruleDialog
}

async function isSearchProviderListed(request: APIRequestContext): Promise<boolean> {
	const response = await request.get('./ocs/v2.php/search/providers', {
		headers: { 'OCS-ApiRequest': 'true', Accept: 'application/json' },
	})
	expect(response.status()).toBe(200)
	const body = await response.json() as { ocs: { data: Array<{ id: string }> } }
	return body.ocs.data.some(({ id }) => id === 'libresign_files')
}

for (const { name, before, after } of [
	{ name: 'hides', before: true, after: false },
	{ name: 'shows', before: false, after: true },
]) {
	test(`an instance admin ${name} LibreSign documents in the unified search`, async ({ page }) => {
		const adminRequest = await createAuthenticatedRequestContext(adminUser, adminPassword)
		const snapshot = await getSystemPolicySnapshot(adminRequest, policyKey)

		try {
			await setSystemPolicyEntry(adminRequest, policyKey, JSON.stringify(before), false)
			expect(await isSearchProviderListed(adminRequest)).toBe(before)

			await login(page.request, adminUser, adminPassword)
			const ruleDialog = await openExistingRule(page)
			await expect(ruleDialog.getByLabel(switchLabel)).toBeChecked({ checked: before })
			await ruleDialog.getByText(switchLabel).click()
			await ruleDialog.getByRole('button', { name: /Save changes/i }).click()
			await expect(ruleDialog).toBeHidden({ timeout: 20000 })

			expect(await isSearchProviderListed(adminRequest)).toBe(after)

			const reopenedDialog = await openExistingRule(page)
			await expect(reopenedDialog.getByLabel(switchLabel)).toBeChecked({ checked: after })
		} finally {
			await restoreSystemPolicySnapshot(adminRequest, policyKey, snapshot)
			await adminRequest.dispose()
		}
	})
}
