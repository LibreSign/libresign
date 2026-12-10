/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Gate B (Playwright UX persistence) proof for P06: signature_stamp
 * Tests that signature stamp template settings persist through API save + page reload.
 */

import { expect, test } from '@playwright/test'

import { bootstrapLibreSignAdmin, ensureCatalogSettingCardVisible } from '../support/footer-policy-workbench.ts'
import { login } from '../support/nc-login.ts'
import { createAuthenticatedRequestContext, getEffectivePolicy } from '../support/policy-api.ts'
import { openPolicyWorkbenchSystemRuleEditor, waitForPolicyWorkbenchIdle } from '../support/policy-workbench-rules.ts'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

test.describe('P06: signature_stamp persists a system rule from the workbench UI', () => {
	test('allows creating and persisting a system rule from workbench UI', async ({ page }) => {
		// Bootstrap: ensure admin context
		await login(page.request, adminUser, adminPassword)
		await bootstrapLibreSignAdmin(page)

		// Navigate to policy workbench
		await page.goto('./settings/admin/libresign', { waitUntil: 'domcontentloaded' })
		await waitForPolicyWorkbenchIdle(page)

		// Ensure the policy card is visible
		const card = await ensureCatalogSettingCardVisible(page, /Signature appearance/i, 'appearance')
		await card.click()

		// Open the rule editor
		const dialog = page.getByRole('dialog').filter({ hasText: /Signature appearance/i }).first()
		await expect(dialog).toBeVisible({ timeout: 10000 })
		await page.getByText(/Loading rules/i).waitFor({ state: 'hidden', timeout: 20000 }).catch(() => {})
		const ruleDialog = await openPolicyWorkbenchSystemRuleEditor(dialog)

		// Wait for the workbench editor to be ready
		await waitForPolicyWorkbenchIdle(page)

		// Pick a render mode different from the current selection so save becomes enabled.
		const renderModeLabels = [
			'Description only',
			'Signer name and description',
			'Signature and description',
			'Signature only',
		]
		for (const label of renderModeLabels) {
			const option = ruleDialog.getByText(label, { exact: true }).first()
			if (!(await option.isVisible().catch(() => false))) {
				continue
			}
			await option.click()
			const saveButton = ruleDialog.getByRole('button', { name: /Save|Create rule|Save changes/i }).first()
			if (await saveButton.isEnabled().catch(() => false)) {
				break
			}
		}

		// Save the change via the Save button
		const saveButton = ruleDialog.getByRole('button', { name: /Save|Create rule|Save changes/i }).first()
		await expect(saveButton).toBeEnabled({ timeout: 10000 })
		const [response] = await Promise.all([
			page.waitForResponse((response) => {
				return response.request().method() === 'POST'
					&& response.url().includes('/apps/libresign/api/v1/policies/compound/system/signature_stamp')
			}),
			saveButton.click(),
		])
		expect(response.status()).toBe(200)

		const savedValues = (response.request().postDataJSON() as { values?: Record<string, unknown> }).values ?? {}
		expect(Object.keys(savedValues).sort()).toEqual(['collect_metadata', 'signature_stamp'])
		expect(typeof savedValues.signature_stamp).toBe('string')
		expect(typeof savedValues.collect_metadata).toBe('boolean')
		const savedRenderMode = JSON.parse(savedValues.signature_stamp as string).render_mode

		// Wait for save confirmation (network idle or success toast)
		await waitForPolicyWorkbenchIdle(page)
		await page.waitForTimeout(1000)

		// Close the dialog/editor
		const closeButton = ruleDialog.locator('button[aria-label="Close"]').first()
		if (await closeButton.isVisible()) {
			await closeButton.click()
		}

		// Reload the page to verify persistence
		await page.reload()
		await waitForPolicyWorkbenchIdle(page)

		// Re-open the same policy to verify the value persisted
		const cardReopen = await ensureCatalogSettingCardVisible(page, /Signature appearance/i, 'appearance')
		await cardReopen.click()

		// Verify that the dialog opens (indicating persistence was successful)
		const dialogReopen = page.getByRole('dialog').filter({ hasText: /Signature appearance/i }).first()
		await expect(dialogReopen).toBeVisible({ timeout: 10000 })

		// Both compound members keep the values that were sent in the compound write
		const adminRequest = await createAuthenticatedRequestContext(adminUser, adminPassword)
		try {
			const [signatureStamp, collectMetadata] = await Promise.all([
				getEffectivePolicy(adminRequest, 'signature_stamp'),
				getEffectivePolicy(adminRequest, 'collect_metadata'),
			])

			expect(JSON.parse(String(signatureStamp?.effectiveValue)).render_mode).toBe(savedRenderMode)
			expect(collectMetadata?.effectiveValue).toBe(savedValues.collect_metadata)
		} finally {
			await adminRequest.dispose()
		}
	})
})
