/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page, Route } from '@playwright/test'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'

import { expect, test } from '@playwright/test'
import { login } from '../support/nc-login.ts'
import { configureOpenSsl, deleteAppConfig, getAppConfig, setAppConfig } from '../support/nc-provisioning.ts'
import { getSmallValidPdfBase64, getSmallValidPdfBuffer } from '../support/pdf-fixtures.ts'
import {
	createAuthenticatedRequestContext,
	getSystemPolicySnapshot,
	restoreSystemPolicySnapshot,
	setSystemPolicyEntry,
} from '../support/policy-api.ts'
import { clickAddSigner } from '../support/request-signature.ts'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

const laboratory = { id: 'laboratory', name: 'CSC laboratory', driverId: 'csc-v1', personalAuthorization: false }
const credential = {
	id: 'synthetic-credential',
	certificateSha256: 'ab'.repeat(32),
	subject: 'CN=Synthetic Signer',
	keyType: 'rsa',
	validTo: '2099-03-04T00:00:00+00:00',
}

let adminRequest: APIRequestContext
let originalExperimentalFeatures: string | null
let originalExternalSigningPolicy: SystemPolicySnapshot
let originalIdentifyMethods: SystemPolicySnapshot

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	adminRequest = await createAuthenticatedRequestContext(adminUser, adminPassword)
	originalExperimentalFeatures = await getAppConfig(adminRequest, 'libresign', 'experimental_features')
	originalExternalSigningPolicy = await getSystemPolicySnapshot(adminRequest, 'external_signing_enabled')
	originalIdentifyMethods = await getSystemPolicySnapshot(adminRequest, 'identify_methods')
	await configureOpenSsl(adminRequest, 'LibreSign Test', {
		C: 'BR',
		OU: ['Organization Unit'],
		ST: 'Rio de Janeiro',
		O: 'LibreSign',
		L: 'Rio de Janeiro',
	})
	await setSystemPolicyEntry(adminRequest, 'external_signing_enabled', JSON.stringify(true), true)
	await setSystemPolicyEntry(adminRequest, 'identify_methods', JSON.stringify({
		factors: [
			{ name: 'account', enabled: true, requirement: 'required', signatureMethods: { clickToSign: { enabled: true } } },
			{ name: 'email', enabled: false, requirement: 'optional' },
		],
	}), true)
})

test.beforeEach(async () => {
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '1')
})

test.afterAll(async () => {
	try {
		await restoreSystemPolicySnapshot(adminRequest, 'identify_methods', originalIdentifyMethods)
		await restoreSystemPolicySnapshot(adminRequest, 'external_signing_enabled', originalExternalSigningPolicy)
	} finally {
		if (originalExperimentalFeatures === null || originalExperimentalFeatures === '') {
			await deleteAppConfig(adminRequest, 'libresign', 'experimental_features')
		} else {
			await setAppConfig(adminRequest, 'libresign', 'experimental_features', originalExperimentalFeatures)
		}
		await adminRequest.dispose()
	}
})

async function uploadPdf(page: Page) {
	await page.goto('./apps/libresign')
	const fileChooserPromise = page.waitForEvent('filechooser')
	await page.getByRole('button', { name: 'Upload', exact: true }).click()
	const fileChooser = await fileChooserPromise
	await fileChooser.setFiles({
		name: `requested-signing-method-${Date.now()}.pdf`,
		mimeType: 'application/pdf',
		buffer: await getSmallValidPdfBuffer(),
	})
}

function addSignerDialog(page: Page) {
	return page.getByRole('dialog', { name: /Add new signer/i }).last()
}

async function createRequestForAdmin(signingMethodRequirement: string): Promise<string> {
	const response = await adminRequest.post('./ocs/v2.php/apps/libresign/api/v1/request-signature', {
		headers: { 'OCS-ApiRequest': 'true', Accept: 'application/json' },
		data: {
			name: `requested-signing-method-${Date.now()}.pdf`,
			status: 1,
			file: { name: 'requested-signing-method.pdf', base64: await getSmallValidPdfBase64() },
			signers: [{ displayName: 'Admin', identifyMethods: [{ method: 'account', value: adminUser, mandatory: 1 }], signingMethodRequirement }],
		},
	})
	expect(response.ok(), await response.text()).toBeTruthy()
	const body = await response.json() as { ocs: { data: { signers: Array<{ sign_request_uuid: string }> } } }
	return body.ocs.data.signers[0].sign_request_uuid
}

function ocs(route: Route, data: unknown) {
	return route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify({ ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data } }),
	})
}

async function offerASigningService(page: Page) {
	await page.route('**/api/v1/signing/external/*/status', (route) => ocs(route, { session: null }))
	await page.route('**/api/v1/signing/external/*/availability', (route) => {
		const body = route.request().postDataJSON() as { integrationId?: string }
		return ocs(route, body.integrationId
			? { integrations: [], credentials: [credential] }
			: { integrations: [laboratory], credentials: [] })
	})
}

async function openSigningPage(page: Page, signRequestUuid: string) {
	await page.goto(`./apps/libresign/p/sign/${signRequestUuid}`)
	await expect(page.getByLabel('PDF document to sign')).toBeVisible({ timeout: 15_000 })
}

function signingSidebar(page: Page) {
	return page.locator('.sign-pdf-sidebar .button-wrapper')
}

const unavailableNotice = 'The person who requested this signature asked you to sign with a certificate from an external signing service, which is not available right now. Contact them to continue.'

test('the requester requires a certificate from a signing service for a signer', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	await uploadPdf(page)
	await clickAddSigner(page)
	const dialog = addSignerDialog(page)
	await dialog.getByRole('button', { name: 'Use my account' }).click()

	await expect(dialog.getByRole('radio', { name: 'Sign using LibreSign' })).toBeChecked()
	await dialog.getByText('Require a digital certificate from a signing service').click()
	const saved = page.waitForResponse((response) => response.url().includes('/api/v1/request-signature') && response.request().method() !== 'GET')
	await dialog.getByRole('button', { name: 'Save' }).click()
	const response = await saved
	expect(response.ok(), await response.text()).toBeTruthy()
	const body = await response.json() as { ocs: { data: { signers: Array<{ metadata?: { signingMethodRequirement?: string } }> } } }
	expect(body.ocs.data.signers[0].metadata?.signingMethodRequirement).toBe('external_certificate')
})

test('the requester is not asked how to sign while experimental features are off', async ({ page }) => {
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '0')
	await login(page.request, adminUser, adminPassword)
	await uploadPdf(page)
	await clickAddSigner(page)
	const dialog = addSignerDialog(page)
	await dialog.getByRole('button', { name: 'Use my account' }).click()

	await expect(dialog.getByRole('textbox', { name: 'Signer name' })).toHaveValue(adminUser)
	await expect(dialog.getByText('How should this person sign?')).toHaveCount(0)
})

test('a signer who must use a signing service goes straight to it', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin('external_certificate')
	await offerASigningService(page)

	await openSigningPage(page, signRequestUuid)

	await expect(signingSidebar(page).getByText('CN=Synthetic Signer')).toBeVisible()
	await expect(signingSidebar(page).getByText('Choose how to sign this document')).toHaveCount(0)
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toHaveCount(0)
})

test('a signer who must use an unavailable signing service is told so and cannot sign with LibreSign', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin('external_certificate')

	await openSigningPage(page, signRequestUuid)

	await expect(signingSidebar(page).getByText(unavailableNotice)).toBeVisible()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toHaveCount(0)
})
