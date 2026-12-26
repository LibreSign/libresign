/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'

import { expect, test } from '@playwright/test'
import { login } from '../support/nc-login.ts'
import { deleteUser, ensureOpenSslRootCertificate, ensureUserExists, setSystemPolicy } from '../support/nc-provisioning.ts'
import { getSystemPolicySnapshot, restoreSystemPolicySnapshot } from '../support/policy-api.ts'
import {
	clickAddSigner,
	selectAccountSigner,
	selectEmailSigner,
	selectIdentifyMethodTab,
} from '../support/request-signature.ts'
import { makeAdminContext, useRequestSignPolicyGuard } from '../support/system-policies.ts'

useRequestSignPolicyGuard()

const ACCOUNT_USER = `edit-saved-signer-${Date.now()}`
const SIGNER_EMAIL = 'edit-saved-signer@libresign.coop'

let identifyMethodsSnapshot: SystemPolicySnapshot

test.beforeEach(async () => {
	const adminContext = await makeAdminContext()
	try {
		identifyMethodsSnapshot = await getSystemPolicySnapshot(adminContext, 'identify_methods')
		await ensureUserExists(adminContext, ACCOUNT_USER)
		await ensureOpenSslRootCertificate(adminContext, 'LibreSign Test')
		await setSystemPolicy(adminContext, 'identify_methods', JSON.stringify({
			factors: [
				{ name: 'account', enabled: true, requirement: 'optional', signatureMethods: { clickToSign: { enabled: true } } },
				{ name: 'email', enabled: true, requirement: 'optional', signatureMethods: { clickToSign: { enabled: true } } },
			],
		}))
	} finally {
		await adminContext.dispose()
	}
})

test.afterEach(async () => {
	const adminContext = await makeAdminContext()
	try {
		await restoreSystemPolicySnapshot(adminContext, 'identify_methods', identifyMethodsSnapshot)
		await deleteUser(adminContext, ACCOUNT_USER)
	} finally {
		await adminContext.dispose()
	}
})

function getSignerLinks(page: Page) {
	return page.locator('#request-signature-tab').getByRole('link', { name: /^Edit signer / })
}

function waitForRequestSaved(page: Page) {
	return page.waitForResponse((response) => response.url().includes('/apps/libresign/api/v1/request-signature')
		&& ['POST', 'PATCH'].includes(response.request().method()))
}

async function saveRequest(page: Page, buttonName: 'Save' | 'Update'): Promise<string> {
	const responsePromise = waitForRequestSaved(page)
	await page.getByRole('dialog').getByRole('button', { name: buttonName, exact: true }).locator('visible=true').click()
	const response = await responsePromise
	expect(response.ok()).toBe(true)
	const responseBody = await response.json()
	await expect(page.getByRole('dialog')).toBeHidden()
	return responseBody.ocs.data.uuid as string
}

test('requester edits saved account and email signers from the sidebar', async ({ page }) => {
	const requestSignatureTab = page.locator('#request-signature-tab')
	const editDialog = page.getByRole('dialog', { name: 'Edit signer' })
	const signerNameInput = page.getByRole('textbox', { name: 'Signer name' }).locator('visible=true')

	await login(
		page.request,
		process.env.NEXTCLOUD_ADMIN_USER ?? 'admin',
		process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin',
	)
	await page.goto('./apps/libresign')
	await page.getByRole('button', { name: 'Upload from URL' }).click()
	await page.getByRole('textbox', { name: 'URL of a PDF file' }).fill('https://raw.githubusercontent.com/LibreSign/libresign/main/tests/php/fixtures/pdfs/small_valid.pdf')
	await page.getByRole('button', { name: 'Send' }).click()

	await clickAddSigner(page)
	await selectIdentifyMethodTab(page, 'Account')
	await selectAccountSigner(page, ACCOUNT_USER, new RegExp(ACCOUNT_USER, 'i'))
	await signerNameInput.fill('Account signer')
	await saveRequest(page, 'Save')

	await clickAddSigner(page)
	await selectIdentifyMethodTab(page, 'Email')
	await selectEmailSigner(page, SIGNER_EMAIL)
	await signerNameInput.fill('Email signer')
	const requestUuid = await saveRequest(page, 'Save')

	const signingOrderSaved = waitForRequestSaved(page)
	await requestSignatureTab.getByText('Sign in order', { exact: true }).click()
	expect((await signingOrderSaved).ok()).toBe(true)
	await expect(requestSignatureTab.getByLabel('Sign in order')).toBeChecked()
	await expect(getSignerLinks(page)).toHaveCount(2)

	await requestSignatureTab.getByRole('link', { name: 'Edit signer Account signer' }).click()
	await expect(editDialog).toBeVisible()
	await expect(signerNameInput).toHaveValue('Account signer')
	await signerNameInput.fill('Account signer updated')
	await saveRequest(page, 'Update')
	await expect(getSignerLinks(page)).toHaveCount(2)
	await expect(getSignerLinks(page).nth(0)).toHaveAccessibleName('Edit signer Account signer updated')
	await expect(getSignerLinks(page).nth(1)).toHaveAccessibleName('Edit signer Email signer')

	await requestSignatureTab.getByRole('link', { name: 'Edit signer Email signer' }).click()
	await expect(editDialog).toBeVisible()
	await expect(editDialog).toContainText(SIGNER_EMAIL)
	await expect(signerNameInput).toHaveValue('Email signer')
	await signerNameInput.fill('Email signer updated')
	await editDialog.getByText('Add custom message', { exact: true }).click()
	await editDialog.getByRole('textbox', { name: 'Custom message' }).fill('Please sign this week')
	await saveRequest(page, 'Update')

	await page.goto(`./apps/libresign/f/filelist/sign?uuid=${requestUuid}`)
	const openSidebarButton = page.getByRole('button', { name: 'Open sidebar' })
	await expect(openSidebarButton.or(getSignerLinks(page).first())).toBeVisible({ timeout: 15_000 })
	if (await openSidebarButton.isVisible()) {
		await openSidebarButton.click()
	}

	await expect(getSignerLinks(page)).toHaveCount(2)
	await expect(getSignerLinks(page).nth(0)).toHaveAccessibleName('Edit signer Account signer updated')
	await expect(getSignerLinks(page).nth(1)).toHaveAccessibleName('Edit signer Email signer updated')

	await getSignerLinks(page).nth(1).click()
	await expect(editDialog).toBeVisible()
	await expect(signerNameInput).toHaveValue('Email signer updated')
	await expect(editDialog.getByRole('textbox', { name: 'Custom message' })).toHaveValue('Please sign this week')
})
